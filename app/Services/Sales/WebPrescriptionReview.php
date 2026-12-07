<?php

namespace App\Services\Sales;

use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class WebPrescriptionReview
{
    public static function canReview(User $user): bool
    {
        return $user->roles()->where('code', 'pharmacist')->where('is_system', true)->exists();
    }

    public static function validate(User $user, array $data): void
    {
        if (! self::canReview($user)) {
            throw ValidationException::withMessages(['prescription_reviewed' => __('pos_rx.pharmacist_required')]);
        }

        Validator::make($data, [
            'prescription_reference' => ['required', 'string', 'max:120'],
            'prescriber_name' => ['required', 'string', 'max:160'],
            'prescription_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'prescription_reviewed' => ['accepted'],
        ], [
            'prescription_reference.required' => __('pos_rx.reference_required'),
            'prescriber_name.required' => __('pos_rx.prescriber_required'),
            'prescription_date.required' => __('pos_rx.date_required'),
            'prescription_date.before_or_equal' => __('pos_rx.date_invalid'),
            'prescription_reviewed.accepted' => __('pos_rx.review_required'),
        ])->validate();
    }
}
