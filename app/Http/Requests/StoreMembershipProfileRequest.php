<?php

namespace App\Http\Requests;

use App\Services\UserAccessService;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreMembershipProfileRequest extends FormRequest
{
    private bool $isRealAdmin = false;

    public function authorize(): bool
    {
        $user = $this->user();
        if (! $user) {
            return false;
        }

        $this->isRealAdmin = app(UserAccessService::class)->isRealAdmin($user, $this);

        return ! $this->isRealAdmin;
    }

    protected function failedAuthorization(): void
    {
        if ($this->isRealAdmin) {
            throw new AuthorizationException('Switch back to your own account to join.');
        }

        parent::failedAuthorization();
    }

    public function rules(): array
    {
        return [
            'user_id' => ['prohibited'],
            'skill_level' => ['required', 'string', Rule::in([
                'beginner',
                'intermediate',
                'advanced',
                'competitive',
            ])],
            'playing_days' => ['required', 'array', 'min:1'],
            'playing_days.*' => ['required', 'integer', 'distinct', Rule::in(range(1, 7))],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'phone_number' => [
                'required',
                'string',
                'max:30',
                'regex:/^[0-9+\-\s()]{7,30}$/',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    $digits = preg_replace('/\D+/', '', (string) $value);
                    if ($digits === null || strlen($digits) < 7) {
                        $fail('Enter a phone number with at least 7 digits.');
                    }
                },
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'playing_days.min' => 'Select at least one playing day.',
            'playing_days.*.distinct' => 'Choose each playing day only once.',
        ];
    }
}
