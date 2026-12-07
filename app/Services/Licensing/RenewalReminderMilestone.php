<?php

namespace App\Services\Licensing;

enum RenewalReminderMilestone
{
    case AnnualThirtyDays;
    case AnnualFifteenDays;
    case AnnualSevenDays;
    case AnnualThreeDays;
    case AnnualOneDay;
    case TrialThreeDays;
    case TrialOneDay;
    case TrialFinalHours;
}
