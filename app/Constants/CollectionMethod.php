<?php

namespace App\Constants;

/**
 * Collection Method Constants
 *
 * The canonical values of the `collection_method` field, the way the data
 * for an indicator is gathered. The vocabulary is shared by the store and
 * the update request so the two cannot drift apart, and it is the list the
 * indicator forms offer.
 */
class CollectionMethod
{
    const MANUAL = 'manual';

    const AUTOMATED = 'automated';

    const SURVEY = 'survey';

    const INTERVIEW = 'interview';

    const OBSERVATION = 'observation';

    const DOCUMENT_REVIEW = 'document_review';

    /**
     * Get all collection methods.
     *
     * @return array<int, string>
     */
    public static function all(): array
    {
        return [
            self::MANUAL,
            self::AUTOMATED,
            self::SURVEY,
            self::INTERVIEW,
            self::OBSERVATION,
            self::DOCUMENT_REVIEW,
        ];
    }

    /**
     * Check if a collection method is valid.
     */
    public static function isValid(string $method): bool
    {
        return in_array($method, self::all(), true);
    }
}
