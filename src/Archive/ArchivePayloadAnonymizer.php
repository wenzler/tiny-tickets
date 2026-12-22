<?php

declare(strict_types=1);

namespace TinyTickets\Archive;

use TinyTickets\Support\Dates;

/**
 * Generic lifecycle anonymisation helper for provider payloads. Providers may
 * add domain-specific transformations before or after calling this helper.
 */
final class ArchivePayloadAnonymizer
{
    private const NAME_KEYS = [
        'name', 'contactname', 'requestername', 'authorname', 'actorname', 'uploadedbyname', 'createdbyname', 'ownername', 'username', 'referrername', 'reviewername', 'decidedbyname', 'preparedbyname', 'releasedbyname', 'requestedbyname', 'approvedbyname', 'rejectedbyname', 'toname', 'fromname', 'accountmanagername',
    ];

    private const EMAIL_KEYS = [
        'email', 'requesteremail', 'toemail', 'fromemail', 'useremail', 'accountemail', 'referreremail', 'contactemail', 'owneremail',
    ];

    private const TEXT_KEYS = [
        'title', 'description', 'notes', 'note', 'comment', 'body', 'bodytext', 'textbody', 'htmlbody', 'subject', 'message', 'messages', 'resolutionnotes', 'fulfillmentnotes', 'decisionnote', 'stakeholdersummary', 'summary', 'markdown', 'content', 'keypeople', 'stakeholders', 'callreason', 'callscriptoverride', 'companynotes', 'contactnotes', 'timeline', 'nextstep', 'budget', 'currentsolution', 'profittrend',
    ];

    private const NULLABLE_PERSONAL_KEYS = [
        'phone', 'requesterphone', 'mobile', 'location', 'requesterlocation', 'jobtitle', 'requesterjobtitle', 'address', 'externalid', 'directoryid', 'directoryscope', 'userid', 'accountmanagerid', 'ownerid', 'assigneeid', 'leadid', 'contactid', 'organisationid', 'companyid', 'customerorganisationid', 'customercontactid', 'siteid', 'contractid', 'productid', 'requestedbyid', 'reportedbyid',
    ];

    /** @param array<string,mixed> $payload @return array<string,mixed> */
    public static function anonymise(array $payload, bool $stamp = true): array
    {
        $value = self::walk($payload);
        if (is_array($value) && $stamp) {
            $value['anonymisedAt'] = Dates::now();
        }
        return is_array($value) ? $value : $payload;
    }

    private static function walk(mixed $value, string $key = ''): mixed
    {
        if (is_string($value)) {
            if (in_array($key, self::EMAIL_KEYS, true)) {
                return $value === '' ? '' : 'anonymised@redacted.invalid';
            }
            if (in_array($key, self::NAME_KEYS, true)) {
                return $value === '' ? '' : 'Anonymised person';
            }
            // Scrub email addresses from any free text even when the key is not known.
            $scrubbed = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', 'anonymised@redacted.invalid', $value);
            return is_string($scrubbed) ? $scrubbed : $value;
        }
        if (!is_array($value)) {
            return $value;
        }
        if ($key === 'blobs') {
            return $value;
        }
        $out = [];
        foreach ($value as $childKey => $child) {
            $keyName = is_string($childKey) ? strtolower($childKey) : '';
            if (is_string($childKey) && in_array($keyName, self::TEXT_KEYS, true) && is_string($child)) {
                $out[$childKey] = $child === '' ? '' : '[anonymised]';
                continue;
            }
            if (is_string($childKey) && in_array($keyName, self::NULLABLE_PERSONAL_KEYS, true) && (is_string($child) || $child === null)) {
                $out[$childKey] = null;
                continue;
            }
            if (in_array($keyName, ['passwordhash', 'apitokens'], true)) {
                $out[$childKey] = is_array($child) ? [] : '';
                continue;
            }
            $out[$childKey] = self::walk($child, $keyName);
        }
        return $out;
    }
}
