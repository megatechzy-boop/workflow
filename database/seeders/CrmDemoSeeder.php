<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadFollowUp;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Local CRM demo only (never on the live site): 2 Sales Executives + dummy leads with fake 90000-series numbers.
 * Run after `migrate:fresh --seed`: php artisan db:seed --class=CrmDemoSeeder
 * Logins (password "password"): admin@workflow.test, sales1@workflow.test, sales2@workflow.test
 */
class CrmDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command->error('CrmDemoSeeder is for a local demo only.');

            return;
        }

        $admin = User::where('role', Role::Admin)->orderBy('id')->firstOrFail();
        $people = [];
        foreach ([['Sam Sales', 'sales1@workflow.test'], ['Tara Sales', 'sales2@workflow.test']] as [$name, $email]) {
            $people[] = User::updateOrCreate(['email' => $email], [
                'name' => $name, 'password' => 'password', 'role' => Role::SalesExecutive, 'is_active' => true, 'email_verified_at' => now(),
            ]);
        }
        [$sam, $tara] = $people;

        // name, business, phone, channel, stage, owner, city, days ago, follow-up in days (null = none), note
        $rows = [
            ['Asha Mehta', 'Asha Dental Care', '90000 10001', 'website', 'new', $sam, 'Pune', 0, null, null],
            ['Ravi Kumar', 'Kumar Sweets', '90000 10002', 'manual', 'contacted', $sam, 'Nagpur', 3, 0, 'Called, will call back'],
            ['Neha Joshi', 'Glow Salon', '90000 10003', 'website', 'interested', $sam, 'Pune', 6, -1, 'Interested, sending details'],
            ['Imran Shaikh', 'Shaikh Motors', '90000 10004', 'manual', 'proposal', $sam, 'Mumbai', 10, 2, 'Price sent'],
            ['Pooja Rao', 'Rao Physio', '90000 10005', 'website', 'negotiation', $sam, 'Nashik', 14, 1, 'Wants 10% off for 6 months'],
            ['Vikas Patil', 'Patil Hardware', '90000 10006', 'manual', 'won', $sam, 'Pune', 20, null, 'Signed for Growth package'],
            ['Kiran Desai', 'Desai Interiors', '90000 10007', 'website', 'new', $tara, 'Thane', 1, null, null],
            ['Sunita Verma', 'Verma Classes', '90000 10008', 'manual', 'contacted', $tara, 'Indore', 4, 0, 'Called, no answer'],
            ['Arjun Nair', 'Nair Ayurveda', '90000 10009', 'website', 'interested', $tara, 'Kochi', 8, 3, 'Asked for sample posts'],
            ['Meera Iyer', 'Iyer Bakes', '90000 10010', 'manual', 'lost', $tara, 'Chennai', 25, null, 'Not interested'],
            ['Rahul Gupta', null, '90000 10011', 'website', 'new', null, 'Delhi', 0, null, null],
            ['Fatima Khan', 'Khan Boutique', '90000 10012', 'manual', 'proposal', $admin, 'Bhopal', 9, -2, 'Price sent'],
        ];

        foreach ($rows as [$name, $business, $phone, $channel, $stage, $owner, $city, $ago, $followIn, $note]) {
            $at = now()->subDays($ago)->setTime(10 + $ago % 7, 15);
            $lead = Lead::create([
                'name' => $name, 'business' => $business, 'phone' => $phone, 'city' => $city, 'channel' => $channel, 'status' => $stage,
                'assigned_to' => $owner?->id, 'created_by' => $channel === 'manual' ? ($owner ?? $admin)->id : null,
                'needs' => $channel === 'website' ? ['Social Media Marketing', 'Google / Meta Ads'] : null,
                'goal' => $channel === 'website' ? 'More enquiries from our city' : null,
                'expected_value' => in_array($stage, ['proposal', 'negotiation', 'won'], true) ? 15000 : null,
                'lost_reason' => $stage === 'lost' ? 'Budget too low' : null,
                'won_at' => $stage === 'won' ? $at->copy()->addDays(5) : null,
                'lost_at' => $stage === 'lost' ? $at->copy()->addDays(3) : null,
            ]);
            $lead->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();

            $history = [['created', 'Lead added · '.Lead::CHANNELS[$channel], $channel === 'manual' ? $owner : null, $at]];
            if ($owner) {
                $history[] = ['assigned', 'Assigned to '.$owner->name, null, $at];
            }
            if ($note) {
                $history[] = ['note', $note, $owner, $at->copy()->addDay()];
            }
            if ($stage !== 'new') {
                $history[] = ['status_changed', 'New → '.Lead::STATUSES[$stage], $owner, $at->copy()->addDays(2)];
            }
            foreach ($history as [$type, $body, $by, $when]) {
                LeadActivity::create(['lead_id' => $lead->id, 'user_id' => $by?->id, 'type' => $type, 'body' => $body, 'created_at' => $when]);
            }

            if ($followIn !== null) {
                LeadFollowUp::create(['lead_id' => $lead->id, 'assigned_to' => $owner?->id, 'created_by' => $owner?->id,
                    'due_at' => now()->addDays($followIn)->setTime(11, 30), 'type' => $followIn % 2 ? 'whatsapp' : 'call', 'note' => 'Follow up on '.strtolower($note)]);
                $lead->refreshNextFollowUp();
            }
            $lead->forceFill(['last_activity_at' => end($history)[3]])->saveQuietly();
        }

        // The same number enquires again from the website: kept as a duplicate of Asha's lead, shown on her page
        Lead::create(['name' => 'Asha M', 'phone' => '+91 90000-10001', 'channel' => 'website', 'needs' => ['SEO'], 'goal' => 'Also want SEO']);

        $this->command->info('CRM demo: '.Lead::count().' leads. Logins: admin@workflow.test, sales1@workflow.test, sales2@workflow.test (password "password").');
    }
}
