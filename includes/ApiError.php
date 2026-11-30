<?php
declare(strict_types=1);

namespace CoinsnapEDD;

defined('ABSPATH') || exit;

// Why the API refused a request. For the log and for wp-admin only, never for a customer.
class ApiError
{
    // HTTP status of the API's answer, or 0 when the server gave none (not reachable, timeout).
    public static function status(\Throwable $e): int
    {
        return ($e instanceof \Coinsnap\Exception\RequestException) ? (int) $e->getCode() : 0;
    }

    // The API's own "message" as plain text of at most 200 characters, or ''. Nothing else of the answer is used.
    public static function reason(\Throwable $e): string
    {
        if (!($e instanceof \Coinsnap\Exception\RequestException) || !method_exists($e, 'getResponseBody')) {
            return '';
        }
        $answer = json_decode(html_entity_decode((string) $e->getResponseBody(), ENT_QUOTES, 'UTF-8'), true);
        if (!is_array($answer)) {
            return '';
        }
        // Coinsnap: {"message": ...} or {"errors":[{"message": ...}]}; BTCPay: {"message": ...} or [{"message": ...}].
        $reason = $answer['message'] ?? ($answer['errors'][0]['message'] ?? ($answer[0]['message'] ?? ($answer['error'] ?? '')));
        if (!is_string($reason)) {
            return '';
        }
        $reason = trim((string) preg_replace('/\s+/', ' ', wp_strip_all_tags($reason)));
        if (function_exists('mb_substr')) {
            return mb_strlen($reason, 'UTF-8') > 200 ? mb_substr($reason, 0, 200, 'UTF-8') : $reason;
        }
        return substr($reason, 0, 200);
    }

    // "status 400: <reason>" for a log line. No keys, secrets, IDs or bodies.
    public static function forLog(\Throwable $e): string
    {
        $reason = self::reason($e);
        // The class name tells a failed connection from an error in the answer; it holds no data.
        return 'status ' . self::status($e) . ($reason !== '' ? ': ' . $reason : '') . ', ' . get_class($e);
    }
}
