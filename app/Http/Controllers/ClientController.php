<?php

namespace App\Http\Controllers;

use App\Models\Calendar;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\MetaAdAccount;
use App\Models\MetaPage;
use App\Models\Package;
use App\Support\ReviewTemplates;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ClientController extends Controller
{
    public function index(Request $request): View
    {
        $clients = Client::query()
            ->with('package')
            ->withCount('users')
            ->when($request->search, fn ($q, $s) => $q->where('name', 'like', "%{$s}%"))
            ->orderBy('name')
            ->paginate(20)
            ->withQueryString();

        return view('clients.index', compact('clients'));
    }

    public function create(): View
    {
        return view('clients.form', ['client' => new Client, 'packages' => $this->packages(), 'metaPages' => MetaPage::orderBy('name')->get(), 'adAccounts' => MetaAdAccount::orderBy('name')->get()]);
    }

    public function store(Request $request): RedirectResponse
    {
        Client::create($this->validated($request));

        return redirect()->route('clients.index')->with('status', 'Client added.');
    }

    public function edit(Client $client): View
    {
        return view('clients.form', ['client' => $client, 'packages' => $this->packages($client), 'metaPages' => MetaPage::orderBy('name')->get(), 'adAccounts' => MetaAdAccount::orderBy('name')->get()]);
    }

    public function update(Request $request, Client $client): RedirectResponse
    {
        $client->update($this->validated($request));

        return redirect()->route('clients.index')->with('status', 'Client updated.');
    }

    public function destroy(Client $client): RedirectResponse
    {
        // the database refuses a client with calendars, but would delete its bills and payments without asking
        if (Calendar::where('client_id', $client->id)->exists() || Invoice::where('client_id', $client->id)->exists()) {
            return redirect()->route('clients.index')->with('status', "{$client->name} was not deleted: it has calendars or bills. Mark it inactive instead (Edit > Active).");
        }
        $client->delete();

        return redirect()->route('clients.index')->with('status', 'Client deleted.');
    }

    /** Active packages, plus the client's current one even if it was made inactive */
    private function packages(?Client $client = null)
    {
        return Package::where('is_active', true)->orWhere('id', $client?->package_id)->orderBy('price')->get();
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'contact_email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'package_id' => ['nullable', 'exists:packages,id'],
            'package_start' => ['nullable', 'date'],
            'meta_page_id' => ['nullable', 'exists:meta_pages,id'],
            'meta_ad_account_id' => ['nullable', 'exists:meta_ad_accounts,id'],
            'gbp_languages' => ['nullable', 'array'],
            'gbp_languages.*' => [Rule::in(array_keys(ReviewTemplates::LANGUAGES))],
            'caption_languages' => ['nullable', 'array'],
            'caption_languages.*' => [Rule::in(array_keys(ReviewTemplates::LANGUAGES))],
            'caption_style' => ['nullable', 'string', 'max:3000'],
        ]);
        // Kept in list order (the first ticked one is the review fallback); none ticked = English
        foreach (['gbp_languages', 'caption_languages'] as $field) {
            $data[$field] = array_values(array_intersect(array_keys(ReviewTemplates::LANGUAGES), $data[$field] ?? [])) ?: ['en'];
        }
        foreach (['gbp_auto_reply', 'is_healthcare'] as $flag) {
            $data[$flag] = $request->boolean($flag);
        }
        $data['is_active'] = $request->boolean('is_active');
        $data['is_internal'] = $request->boolean('is_internal');

        return $data;
    }
}
