<?php

namespace App\Models;

use App\Enums\CalendarStatus;
use App\Enums\Permission;
use App\Enums\Role;
// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use NotificationChannels\WebPush\HasPushSubscriptions;
use Illuminate\Support\Facades\DB;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, HasPushSubscriptions, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'client_id',
        'is_active',
        'monthly_salary',
    ];

    /**
     * Default attribute values.
     */
    protected $attributes = [
        'role' => 'graphic_designer',
        'is_active' => true,
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => Role::class,
            'is_active' => 'boolean',
        ];
    }

    /** Members who can get tasks: active Designers/Editors (or only the given roles) */
    /** Active team members (everyone except Customers): attendance and salary */
    public static function staff()
    {
        return self::where('is_active', true)->where('role', '!=', Role::Client)->orderBy('name')->get();
    }

    public static function creators(?array $roles = null)
    {
        return static::whereIn('role', $roles ?? [Role::GraphicDesigner, Role::VideoEditor])
            ->where('is_active', true)->orderBy('name')->get(['id', 'name', 'role']);
    }

    /** Permissions loaded once per request (role + extra) */
    private ?array $permissionCache = null;

    public function hasPermission(Permission $permission): bool
    {
        if ($this->isAdmin()) {
            return true; // Admin always has everything, so nobody gets locked out
        }
        if ($this->role === Role::Client) {
            return false; // Customers never get internal permissions
        }
        if (! $permission->allowedForRole($this->role)) {
            return false; // Sales Executive: CRM permissions only, whatever is stored
        }

        $this->permissionCache ??= DB::table('role_permissions')->where('role', $this->role->value)->pluck('permission')
            ->merge(DB::table('user_permissions')->where('user_id', $this->id)->pluck('permission'))
            ->unique()->all();

        return in_array($permission->value, $this->permissionCache, true);
    }

    public function extraPermissions(): array
    {
        return DB::table('user_permissions')->where('user_id', $this->id)->pluck('permission')->all();
    }

    /** Active non-customer users that have the permission (via role or extra) */
    public static function withPermission(Permission $permission, ?int $clientId = null)
    {
        $roles = DB::table('role_permissions')->where('permission', $permission->value)->pluck('role')->push(Role::Admin->value);
        $ids = DB::table('user_permissions')->where('permission', $permission->value)->pluck('user_id');

        return static::where('is_active', true)->where('role', '!=', Role::Client)
            ->where(fn ($q) => $q->whereIn('role', $roles)->orWhereIn('id', $ids))
            ->orderBy('name')->get() // whole users: Notify needs is_active and the email
            ->filter(fn (User $u) => $permission->allowedForRole($u->role))->values()
            ->when($clientId, fn ($users) => $users->filter(fn (User $u) => $u->canSeeBrand($clientId))->values()); // only people who may open this brand
    }

    /** @mention handle: "Team Member" => "teammember" */
    public function handle(): string
    {
        return mb_strtolower(preg_replace('/\s+/u', '', $this->name));
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** Brands a team member works on (a Customer uses client_id instead) */
    public function brands(): BelongsToMany
    {
        return $this->belongsToMany(Client::class)->orderBy('name');
    }

    public function hasRole(Role|string ...$roles): bool
    {
        foreach ($roles as $role) {
            $value = $role instanceof Role ? $role->value : $role;
            if ($this->role?->value === $value) {
                return true;
            }
        }

        return false;
    }

    private ?array $brandLimitCache = null;

    /** Social Media Manager with brands ticked (Admin > Users) works only on those brands; null = all brands */
    public function brandLimit(): ?array
    {
        if ($this->role === Role::SalesExecutive) {
            return [0]; // no brand at all: Sales Executives do not work on client content
        }
        if ($this->role !== Role::SocialMediaManager) {
            return null;
        }
        $this->brandLimitCache ??= [$this->brands()->pluck('clients.id')->all()];

        return $this->brandLimitCache[0] ?: null;
    }

    public function canSeeBrand(?int $clientId): bool
    {
        $limit = $this->brandLimit();

        return $limit === null || in_array($clientId, $limit, true);
    }

    /** Brands whose posts this SMM reviews from start to end (Admin > Users > Brands; needs the approve permission) */
    public function reviewBrandIds(): array
    {
        return $this->role === Role::SocialMediaManager && $this->hasPermission(Permission::ApproveContent)
            ? ($this->brandLimit() ?? []) : [];
    }

    /** Designer / Editor: calendars and schedule show only the rows whose task is theirs */
    public function seesOnlyOwnRows(): bool
    {
        return $this->role->isCreator() && ! $this->hasPermission(Permission::ViewAllTasks);
    }

    /** Draft calendars are seen only by their creator, Admin and Ops Manager */
    public function seesAllDrafts(): bool
    {
        return in_array($this->role, [Role::Admin, Role::Manager], true);
    }

    /** Query filter: hide other people's draft calendars (Designers / Editors keep the rows of their tasks: the lists show only those) */
    public static function draftFilter(User $user): \Closure
    {
        return fn ($q) => $user->seesAllDrafts() ? $q
            : $q->where(fn ($w) => $w->where('status', '!=', CalendarStatus::Draft)->orWhere('created_by', $user->id)
                ->when($user->seesOnlyOwnRows(), fn ($o) => $o->orWhereHas('items.task', fn ($t) => $t->where('assigned_to', $user->id))));
    }

    /** Sales Executive: CRM only (see RestrictSalesExecutive for the pages they may open) */
    public function isSalesExecutive(): bool
    {
        return $this->role === Role::SalesExecutive;
    }

    public function isAdmin(): bool
    {
        return $this->role === Role::Admin;
    }
}
