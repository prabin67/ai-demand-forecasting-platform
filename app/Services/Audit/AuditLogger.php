<?php

namespace App\Services\Audit;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

class AuditLogger
{
    /**
     * @param  array<string, mixed>  $properties  ids, quantities and field changes only
     */
    public static function record(
        string $event,
        string $description,
        ?Model $subject = null,
        array $properties = [],
        ?int $organizationId = null,
    ): AuditLog {
        $organizationId ??= $subject?->organization_id ?? auth()->user()?->organization_id;

        if ($organizationId === null) {
            throw new InvalidArgumentException('An audit entry needs an organization.');
        }

        $log = new AuditLog([
            'event' => $event,
            'description' => mb_substr($description, 0, 500),
            'properties' => $properties === [] ? null : $properties,
            'auditable_type' => $subject === null ? null : $subject::class,
            'auditable_id' => $subject?->getKey(),
        ]);

        $log->organization_id = $organizationId;
        $log->user_id = auth()->id();
        $log->save();

        return $log;
    }
}
