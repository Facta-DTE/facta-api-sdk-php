<?php

declare(strict_types=1);

namespace Facta\Api;

/**
 * `event_cursor_expired` (HTTP 410): the cursor is older than what Facta keeps (30 days). The events between it and
 * now cannot be replayed. Read your documents again (`listDocuments()`, `syncDrafts()`), then continue from
 * {@see EventCursorExpiredError::getHead()}: store it as your cursor.
 */
final class EventCursorExpiredError extends FactaError
{
    public static function from(FactaError $source): self
    {
        return new self(
            $source->getErrorCode(),
            $source->getMessage(),
            $source->getStatus(),
            $source->getDetails(),
            $source->getRetryAfterMs()
        );
    }

    /** The highest cursor retention already removed, or null. */
    public function getRetentionFloor(): ?string
    {
        return $this->detailString('retentionFloor');
    }

    /** The company's current last cursor: where to continue after reading everything again. */
    public function getHead(): ?string
    {
        return $this->detailString('head');
    }

    private function detailString(string $name): ?string
    {
        $details = $this->getDetails();
        $value = is_object($details) ? ($details->{$name} ?? null) : (is_array($details) ? ($details[$name] ?? null) : null);
        return is_string($value) ? $value : null;
    }
}
