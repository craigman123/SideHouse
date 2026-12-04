<?php

namespace App\Http\Requests;

use App\Models\MembershipPlan;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreMembershipPlanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $type = $this->input('type');
        $plan = $this->route('membershipPlan');
        $isSummaryRequest = in_array($this->route()?->getName(), [
            'admin.memberships.summary',
            'owner.memberships.summary',
        ], true);
        if (! $plan && $isSummaryRequest && $this->filled('editing_plan_id')) {
            $plan = MembershipPlan::query()->find($this->input('editing_plan_id'));
        }
        $isUpdate = $plan instanceof MembershipPlan;
        $expiryDateChanged = ! $isUpdate
            || $this->input('expiry_date') !== $plan->expiry_date?->toDateString();
        $expiryNeedsFutureDate = ! $isUpdate
            || $expiryDateChanged
            || $type !== $plan->type;

        if ($this->input('discount_type') === 'percentage') {
            $discountValue = ['required', 'integer', 'min:1', 'max:100'];
        } else {
            $discountValue = ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:99999999.99'];
        }

        $expiryDate = ['nullable', 'date'];
        if ($type === 'coupon' && $this->filled('expiry_date')) {
            $expiryDate[] = 'after_or_equal:'.CarbonImmutable::now('Asia/Manila')->toDateString();
        } elseif ($expiryNeedsFutureDate && $this->filled('expiry_date')) {
            $expiryDate[] = 'after:today';
        }

        $players = $type === 'card'
            ? ['required', 'integer', 'min:1', 'max:2147483647']
            : ['nullable', 'integer', 'min:1', 'max:2147483647'];

        return [
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'price' => ['exclude_unless:type,card', 'required', 'numeric', 'min:0', 'max:99999999.99', 'decimal:0,2'],
            'type' => ['required', Rule::in(config('coupons.enabled') ? ['coupon', 'card'] : ['card'])],
            'discount_type' => ['required', 'in:percentage,fixed'],
            'discount_value' => $discountValue,
            'players' => $players,
            'expiry_date' => $expiryDate,
            'status' => ['sometimes', 'required', 'in:active,inactive'],
        ];
    }
}
