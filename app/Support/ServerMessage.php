<?php

namespace App\Support;

use App\Exceptions\ExternalApiException;
use App\Http\Middleware\WithoutCredentials;

/**
 * The reason given by a server, a panel or a registrar, ready to be shown to the staff, stored or logged:
 * it keeps the status, the text and the host, and leaves out what would open the server.
 */
final class ServerMessage
{
    private const FILTERED = '***';

    private const SEPARATOR = '\]?\\\\?["\']?\s*(?:=>|[=:])\s*';

    public static function clean(string $message): string
    {
        $message = self::replace('~(:\\\\?/\\\\?/)[^\s/?\#"\'<>`]*@~', '$1', $message);
        $message = self::replace('~(:\\\\?/\\\\?/[^\s?\#"\'<>`]*)\?[^\s"\'<>`]*~', '$1', $message);
        $message = self::replace('~(?<=[\w/])[?\#][^\s=?\#"\'<>`]+=[^\s"\'<>`]*~', '', $message);
        $message = self::replace('~\b(authorization'.self::SEPARATOR.'\[?\s*\\\\?["\']?)(?:digest\s[^\r\n]*|(?:[a-z]+\s+)?[^\s"\'\\\\]+)~i', '$1'.self::FILTERED, $message);
        // A word made of letters only is a sentence ("Bearer authentication required"), not a token.
        $message = self::replace('~\b(bearer\s+)(?=[^\s"\']*\d)[^\s"\']+~i', '$1'.self::FILTERED, $message);

        return self::withoutNamedCredentials($message);
    }

    /** Only for the refusal of a server: any other failure goes through report_failure(). */
    public static function of(ExternalApiException $refusal): string
    {
        return self::clean($refusal->getMessage());
    }

    private static function withoutNamedCredentials(string $message): string
    {
        preg_match_all('~(?<![\w-])[a-z][\w-]*(?='.self::SEPARATOR.')~i', $message, $names);
        foreach (array_unique($names[0]) as $name) {
            if (! self::namesCredential($name)) {
                continue;
            }
            $quoted = '\\\\"(?:(?!\\\\").)*(?:\\\\")?|"(?:\\\\.|[^"\\\\])*"?|\'(?:\\\\.|[^\'\\\\])*\'?';
            // "Password: too short" is a reason: after a colon, a word made of letters only is kept.
            $sentence = '(?!:\s*[a-z]+[.,!]?(?:\s|$))';
            $message = self::replace('~(?<![\w-])('.$name.'(?:\]?\\\\?["\']?\s*(?:=>|=)|\\\\?["\']\s*:|\]?\s*'.$sentence.':)\s*)(?!\*{3})(?:'.$quoted.'|[^\s"\'&<>`\[{]+)~is', '$1'.self::FILTERED, $message);
        }

        return $message;
    }

    private static function namesCredential(string $name): bool
    {
        return WithoutCredentials::namesCredential(str_replace('-', '_', $name)) || preg_match('/(?<!by)pass$|pwd$/i', $name) === 1;
    }

    /** A message that cannot be read is not handed over as it came. */
    private static function replace(string $pattern, string $replacement, string $message): string
    {
        return preg_replace($pattern, $replacement, $message) ?? self::FILTERED;
    }
}
