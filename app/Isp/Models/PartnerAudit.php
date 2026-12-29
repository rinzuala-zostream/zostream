<?php

namespace App\Isp\Models;

use Illuminate\Database\Eloquent\Model;

class PartnerAudit extends Model
{
    protected $table = 'isp_partner_audits';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::creating(function (self $audit): void {
            $audit->actor_name = $audit->actor_id ? User::find($audit->actor_id)?->name : 'System';
        });
    }

    protected function casts(): array
    {
        return ['details' => 'array'];
    }

    public function description(): string
    {
        $details = $this->details;

        return match ($this->action) {
            'service_period_created' => 'Customer #'.($details['customer_id'] ?? '').': '.($details['starts_on'] ?? '').' to '.($details['ends_on'] ?? ''),
            'branch_created' => 'Parent A share: '.($details['parent_share_percentage'] ?? '').'%.',
            'branch_settings_updated' => 'Branch settings saved. Parent A share: '.($details['after']['parent_share_percentage'] ?? $details['before']['parent_share_percentage'] ?? '').'%.',
            'branch_access_updated' => (! empty($details['access_suspended']) ? 'Branch suspended. ' : 'Branch restored. ').($details['reason'] ?? ''),
            'parent_customer_access' => 'Customer #'.($details['customer_id'] ?? '').': '.($details['status'] ?? '').'. '.($details['reason'] ?? ''),
            'customer_service_updated' => 'Customer #'.($details['customer_id'] ?? '').': '.($details['after']['status'] ?? '').'; expiry '.substr((string) ($details['after']['expires_at'] ?? ''), 0, 10),
            'customer_deleted' => 'Customer removed: '.($details['username'] ?? ''),
            'settlement_submitted' => '₹'.number_format((float) ($details['amount'] ?? 0), 2).' · '.($details['reference'] ?? ''),
            'settlement_confirmed', 'settlement_rejected' => 'Settlement #'.($details['settlement_id'] ?? '').'. '.($details['review_note'] ?? ''),
            default => '',
        };
    }
}
