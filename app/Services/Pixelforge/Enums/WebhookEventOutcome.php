<?php

namespace App\Services\Pixelforge\Enums;

enum WebhookEventOutcome: string
{
    /** The generation moved to the status in the event. */
    case Applied = 'applied';

    /** The generation was already at or past that status; nothing changed. */
    case Stale = 'stale';

    /**
     * Pixelforge succeeded (and billed us) for a generation we had already failed.
     * Usage is stored, the status and the user are left alone.
     */
    case UnbilledLoss = 'unbilled_loss';

    /** A ping or a type this app does not handle. */
    case Ignored = 'ignored';

    /** No local generation matched the Pixelforge id or the metadata. */
    case Unmatched = 'unmatched';

    /** data.object did not have the documented shape. */
    case InvalidPayload = 'invalid_payload';
}
