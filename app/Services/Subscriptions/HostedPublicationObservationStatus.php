<?php

namespace App\Services\Subscriptions;

enum HostedPublicationObservationStatus: string
{
    case NoConfirmedPublication = 'no_confirmed_publication';
    case AwaitingCorroboration = 'awaiting_corroboration';
    case ConfirmedObservation = 'confirmed_observation';
}
