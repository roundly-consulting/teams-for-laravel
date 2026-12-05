<?php

declare(strict_types=1);

namespace RoundlyConsulting\Teams\Actions;

use Illuminate\Database\Eloquent\Builder;
use RoundlyConsulting\Teams\DataTransferObjects\RespondToJoinRequestData;
use RoundlyConsulting\Teams\Enums\JoinRequestStatus;
use RoundlyConsulting\Teams\Events\JoinRequestDenied;
use RoundlyConsulting\Teams\Exceptions\JoinRequestNotPendingException;
use RoundlyConsulting\Teams\Models\JoinRequest;

final readonly class DenyJoinRequestAction
{
    /**
     * Deny a pending join request. The pending → denied transition is a
     * conditional UPDATE, so it can never overwrite a concurrent approval.
     *
     * A pending request past its `expires_at` counts as resolved even before the
     * expiry sweep marks it: the claim requires no expiry or one still ahead.
     *
     * @throws JoinRequestNotPendingException when the request was already resolved or has expired
     */
    public function execute(JoinRequest $request, RespondToJoinRequestData $data): JoinRequest
    {
        $claimed = $request->newQuery()
            ->whereKey($request->getKey())
            ->where('status', JoinRequestStatus::Pending->value)
            ->where(static fn (Builder $query): Builder => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->update([
                'status' => JoinRequestStatus::Denied->value,
                'responded_by_type' => $data->responder->getMorphClass(),
                'responded_by_id' => $data->responder->getKey(),
                'responded_at' => now(),
            ]);

        if ($claimed === 0) {
            throw JoinRequestNotPendingException::for($request);
        }

        $request->refresh();

        JoinRequestDenied::dispatch($request);

        return $request;
    }
}
