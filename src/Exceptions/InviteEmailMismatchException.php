<?php

declare(strict_types=1);

namespace RoundlyConsulting\Teams\Exceptions;

use RoundlyConsulting\Teams\Models\Invite;

final class InviteEmailMismatchException extends TeamsException
{
    /**
     * The message never names the invited address: whoever holds the code would learn it.
     */
    public static function for(Invite $invite): self
    {
        return new self(trans('teams::errors.invite_email_mismatch'));
    }
}
