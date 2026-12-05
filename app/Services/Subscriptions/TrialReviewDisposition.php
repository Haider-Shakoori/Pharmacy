<?php

namespace App\Services\Subscriptions;

enum TrialReviewDisposition: string
{
    case NewReviewCandidate = 'new_review_candidate';
    case ExistingPharmacyTrial = 'existing_pharmacy_trial';
    case VerifiedDeviceReuse = 'verified_device_reuse';
    case AuthorizedExceptionReview = 'authorized_exception_review';
}
