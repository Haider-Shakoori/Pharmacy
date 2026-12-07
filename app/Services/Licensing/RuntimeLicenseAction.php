<?php

namespace App\Services\Licensing;

enum RuntimeLicenseAction
{
    case ViewHistory;
    case ViewReports;
    case ViewInventory;
    case PrintExistingInvoice;
    case ExportOwnRecords;
    case LocalBackup;
    case RenewSubscription;
    case VerifyOrRecover;
    case OperationalWrite;
}
