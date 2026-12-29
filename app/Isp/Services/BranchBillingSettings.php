<?php

namespace App\Isp\Services;

use App\Isp\Models\Branch;
use App\Isp\Models\PartnerSettlement;
use App\Isp\Models\ServicePeriod;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BranchBillingSettings
{
    public static function rules(): array
    {
        return [
            'billing_type' => ['sometimes', Rule::in(['standard', 'bandwidth_only', 'sub_branch'])],
            'parent_branch_id' => ['required_if:billing_type,sub_branch', 'nullable', 'integer', 'exists:branches,id'],
            'parent_share_percentage' => ['required_if:billing_type,sub_branch', 'nullable', 'numeric', 'min:0', 'max:100'],
            'bandwidth_mbps' => ['required_if:billing_type,bandwidth_only', 'nullable', 'numeric', 'min:0.01', 'max:9999999.99'],
            'bandwidth_rate' => ['required_if:billing_type,bandwidth_only', 'nullable', 'numeric', 'min:0.01', 'max:999999.99'],
            'bandwidth_gst' => ['required_if:billing_type,bandwidth_only', 'nullable', 'numeric', 'min:0', 'max:100'],
            'bandwidth_due_day' => ['required_if:billing_type,bandwidth_only', 'nullable', 'integer', 'min:1', 'max:31'],
        ];
    }

    public static function prepare(array $data, ?Branch $branch): array
    {
        $type = $data['billing_type'] ?? $branch?->billing_type ?? 'standard';
        if ($branch?->isBandwidthOnly() && $type !== 'bandwidth_only' && $branch->childBranches()->exists()) {
            throw ValidationException::withMessages(['billing_type' => 'Move all sub-branches before changing this bandwidth partner.']);
        }
        if ($type === 'sub_branch') {
            if ($branch && ! $branch->isSubBranch() && $branch->customers()->exists()) {
                throw ValidationException::withMessages(['billing_type' => 'Create a new sub-branch so existing customer payments and validity are not reclassified.']);
            }
            $parentId = $data['parent_branch_id'] ?? $branch?->parent_branch_id;
            $parent = Branch::lockForUpdate()->find($parentId);
            if (! $parent?->isBandwidthOnly() || ! $parent->is_active || $parent->parent_branch_id
                || ($branch && (int) $parentId === $branch->id)) {
                throw ValidationException::withMessages(['parent_branch_id' => 'Choose an active, top-level Bandwidth Only partner.']);
            }
            $data['parent_branch_id'] = $parent->id;
            $data['parent_share_percentage'] ??= $branch?->parent_share_percentage;
            $data['operator_percentage'] = null;
            $data['ott_deduction'] = null;
        } elseif ($branch?->parent_branch_id || array_key_exists('parent_branch_id', $data)) {
            $data['parent_branch_id'] = null;
            $data['parent_share_percentage'] = null;
        }
        if ($branch?->isSubBranch()
            && ($type !== 'sub_branch' || (int) $data['parent_branch_id'] !== (int) $branch->parent_branch_id)
            && (ServicePeriod::where('branch_id', $branch->id)->exists()
                || PartnerSettlement::where('branch_id', $branch->id)->exists()
                || $branch->customers()->exists())) {
            throw ValidationException::withMessages(['parent_branch_id' => 'A sub-branch with customers or sharing history must retain its parent and billing type.']);
        }
        if ($branch?->isBandwidthOnly() && $type !== 'bandwidth_only'
            && $branch->bandwidthInvoices()->whereNull('paid_at')->exists()) {
            throw ValidationException::withMessages(['billing_type' => 'Settle all bandwidth invoices before changing the branch type.']);
        }
        if ($type === 'bandwidth_only') {
            $data['operator_percentage'] = null;
            $data['ott_deduction'] = null;
            if (! $branch?->isBandwidthOnly()) {
                $data['bandwidth_started_at'] = today()->toDateString();
            }
        }

        return $data;
    }
}
