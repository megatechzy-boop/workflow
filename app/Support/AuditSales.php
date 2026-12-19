<?php

namespace App\Support;

use App\Enums\Role;
use App\Models\AuditOrder;
use App\Models\Lead;
use App\Models\MetaLead;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * The ₹499 Instagram audit: the form makes a CRM lead + an order, Cashfree takes the money (order id wfa_{id}_{random}),
 * the return page and the webhook both end in record(), which asks Cashfree itself and marks the order paid once.
 */
class AuditSales
{
    public const NEED = 'Instagram audit ₹499';

    /** Test keys take no real money: never on the live site */
    public static function canPay(): bool
    {
        return Cashfree::ready() && ! (Cashfree::testMode() && app()->isProduction());
    }

    /** The same number sent again within a day and not paid yet = the same order (no second lead) */
    public static function order(array $data, ?string $ad): AuditOrder
    {
        $phone = MetaLead::phoneKey($data['phone']);
        $fields = ['name' => $data['name'], 'instagram' => $data['instagram'], 'business_type' => $data['business_type']];
        $open = AuditOrder::where('phone', $phone)->state('unpaid')->whereNotNull('lead_id')->where('created_at', '>=', now()->subDay())->latest('id')->first();
        if ($open) {
            $open->update($fields + ($ad ? ['ad' => $ad] : []));

            return $open;
        }

        $lead = LeadIntake::capture([
            'name' => $data['name'], 'phone' => $phone, 'needs' => [self::NEED],
            'goal' => "Instagram: @{$data['instagram']}\nBusiness: {$data['business_type']}",
            'budget' => $data['budget'], 'timeline' => $data['timeline'],
            'source_detail' => '₹499 audit · '.AuditOrder::adName($ad),
        ], 'website');
        $lead->log('consent', 'Agreed to the privacy policy ('.Lead::PRIVACY_VERSION.') and to messages / calls about the audit on the ₹499 audit form');

        return AuditOrder::create($fields + ['lead_id' => $lead->duplicate_of_id ?? $lead->id, 'phone' => $phone, 'ad' => $ad,
            'amount' => (int) config('business.audit.price')]);
    }

    /** @return array{session: string, mode: string} */
    public static function checkout(AuditOrder $order): array
    {
        $id = "wfa_{$order->id}_".Str::lower(Str::random(12));

        return Cashfree::create($id, $order->amount, ['customer_id' => "audit_{$order->id}", 'customer_phone' => $order->phone, 'customer_name' => $order->name],
            URL::signedRoute('audit.pay', ['order' => $order, 'order_id' => $id]), 'Instagram Growth Audit');
    }

    /** Null when not paid (yet) or not an audit order */
    public static function record(string $orderId): ?AuditOrder
    {
        $order = preg_match('/^wfa_(\d+)_[a-z0-9]{12}$/', $orderId, $m) ? AuditOrder::find((int) $m[1]) : null;
        $paid = $order ? Cashfree::paid($orderId) : null;
        if (! $paid || $paid['amount'] < $order->amount) {
            return null;
        }

        // the return page and the webhook may come at the same moment
        $new = DB::transaction(function () use ($order, $paid) {
            $row = AuditOrder::whereKey($order->id)->lockForUpdate()->first();
            if ($row->paid_at) {
                return false;
            }

            return $row->update(['paid_at' => now(), 'due_at' => now()->addHours((int) config('business.audit.hours')),
                'gateway_ref' => $paid['ref'], 'method' => $paid['method']]);
        });
        $order->refresh();
        $lead = $order->lead;
        if ($new) {
            self::paid($order, $lead);
        } elseif ($order->gateway_ref !== $paid['ref'] && $lead && ! $lead->activities()->where('type', 'audit')->where('body', 'like', "%{$paid['ref']}%")->exists()) {
            $lead->log('audit', "Paid twice: a second ₹{$paid['amount']} came for the same audit ({$paid['ref']}). Refund it in Cashfree.");
            self::tell($lead, 'Audit paid twice', "{$order->name} paid ₹{$paid['amount']} again. Refund one payment in Cashfree.");
        }

        return $order;
    }

    public static function sent(AuditOrder $order, User $by): void
    {
        if (! $order->toSend()) {
            return;
        }
        $order->update(['sent_at' => now()]);
        $order->lead->log('audit', 'Audit PDF sent'.($order->sent_at->gt($order->due_at) ? ' (after the 48 hours)' : ''), $by);
        self::closeFollowUp($order, 'Audit sent');
    }

    /** The money itself goes back in Cashfree; this only marks it here */
    public static function refunded(AuditOrder $order, User $by): void
    {
        if (! $order->paid_at || $order->refunded_at) {
            return;
        }
        $order->update(['refunded_at' => now()]);
        $order->lead->log('audit', "Audit ₹{$order->amount} marked refunded", $by);
        self::closeFollowUp($order, 'Audit refunded');
    }

    private static function paid(AuditOrder $order, ?Lead $lead): void
    {
        if (! $lead) {
            return;
        }
        $by = $order->due_at->format('d M, h:i a');
        $lead->log('audit', "₹{$order->amount} paid for the audit ({$order->method}). Send the PDF by {$by}.");
        // planned a day before the deadline, so the 9 am follow-up message comes in time
        $lead->followUps()->create(['assigned_to' => $lead->assigned_to, 'due_at' => $order->due_at->copy()->subDay(), 'type' => 'whatsapp',
            'note' => "Send the Instagram audit PDF (order {$order->id}), last time {$by}"]);
        $lead->refreshNextFollowUp();
        self::tell($lead, "₹{$order->amount} audit paid", "{$order->name} (@{$order->instagram}) paid. Send the PDF by {$by}.");
    }

    private static function tell(Lead $lead, string $title, string $message): void
    {
        Notify::send(Notify::role(Role::Admin)->push($lead->assignee), $title, $message, route('crm.leads.show', $lead));
    }

    private static function closeFollowUp(AuditOrder $order, string $outcome): void
    {
        $order->lead->followUps()->whereNull('done_at')->where('note', 'like', "%(order {$order->id})%")->update(['done_at' => now(), 'outcome' => $outcome]);
        $order->lead->refreshNextFollowUp();
    }
}
