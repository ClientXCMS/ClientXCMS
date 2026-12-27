<?php

/*
 * This file is part of the CLIENTXCMS project.
 * It is the property of the CLIENTXCMS association.
 *
 * Personal and non-commercial use of this source code is permitted.
 * However, any use in a project that generates profit (directly or indirectly),
 * or any reuse for commercial purposes, requires prior authorization from CLIENTXCMS.
 *
 * To request permission or for more information, please contact our support:
 * https://clientxcms.com/client/support
 *
 * Learn more about CLIENTXCMS License at:
 * https://clientxcms.com/eula
 *
 * Year: 2025
 */

namespace App\Services\Mail;

use App\Models\Provisioning\Service;
use DOMElement;
use DOMNode;
use Masterminds\HTML5;

/**
 * Tells which variables of one mail would leave with an address: a remote image, a style sheet or a link built
 * with {{ code }} hands the value to the host it names. It reads the finished HTML of the mail, where every
 * variable was replaced by a marker, so HTML, Markdown and the mail theme are all covered.
 *
 * What a mail program loads by itself takes variables only for this site. A link needs a click: it may also carry
 * the variables listed here. Any other variable counts as a credential.
 */
class VariablePlacement
{
    /** Last part of the name of the variables that a link to another site may carry. An extension adds its own with app('extension')->addMailLinkVariables(). */
    private const LINK_VARIABLES = [
        'firstname', 'lastname', 'full_name', 'fullname', 'email', 'phone', 'city', 'country', 'locale', 'lang', 'username',
        'id', 'identifier', 'name', 'type', 'status', 'billing', 'price', 'total', 'expires_at', 'product_name', 'server_name',
        'address', 'port', 'ip', 'ips', 'hostname', 'domain', 'subject', 'department', 'app', 'days', 'count', 'expires_in',
    ];

    /** Text typed by a person, whose Markdown is shown. */
    private const MARKDOWN_VARIABLES = ['message'];

    /** Random: a template that could write a marker itself would vouch for another variable. */
    private string $token;

    /** @var array<int, array{path: string, link: bool}> */
    private array $variables = [];

    private bool $linksAreShared = false;

    public function __construct()
    {
        $this->token = 'v'.bin2hex(random_bytes(12)).'n';
    }

    /**
     * Same words, lines and spaces as the value, so that it splits the text around it in the same way.
     */
    public function mark(int $index, string $path, string $value): string
    {
        $this->variables[$index] = ['path' => $path, 'link' => preg_match('/(^|[._])url$/i', $path) === 1 && preg_match('#^https?://[^/]#i', $value) === 1];

        return preg_replace('/\S+/', $this->token.$index.'e', $value);
    }

    /**
     * Whether the values must be printed as plain text (see asText): Markdown in a value, or just "5" before
     * ". ", can turn the text around it into an image that the markers do not show.
     *
     * @param  string  $source  text of the mail with the markers, before Markdown is read
     */
    public function needsPlainValues(string $source): bool
    {
        return $this->carriesCredential() || preg_match('/!\[|\]\s*[(\[:]/', $source) === 1;
    }

    public function keepsMarkdown(string $path): bool
    {
        return in_array($path, self::MARKDOWN_VARIABLES, true) && ! $this->carriesCredential();
    }

    private function carriesCredential(): bool
    {
        foreach ($this->variables as $variable) {
            if (! $variable['link'] && ! in_array($variable['path'], self::MARKDOWN_VARIABLES, true) && ! $this->isLinkVariable($variable['path'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Writes an escaped value so that Markdown reads it as plain text.
     */
    public static function asText(string $value): string
    {
        return preg_replace_callback(
            '/&(?:#\d+|#x[0-9a-f]+|[a-z][a-z0-9]*);|[!-\/:-@\[-`{-~]|(?<!\S)\d/i',
            fn (array $match) => strlen($match[0]) > 1 ? $match[0] : '&#'.ord($match[0]).';',
            $value
        );
    }

    /**
     * @param  string  $html  the finished mail
     * @param  string  $source  its text before Markdown is read
     * @return array<int, true> indexes of the variables to leave out
     */
    public function unsafe(string $html, string $source): array
    {
        $safe = [];
        $unsafe = [];
        // An image can point to the address that a Markdown link definition ("[label]: address") gives to a link.
        $this->linksAreShared = str_contains($source, ']:');
        $document = (new HTML5(['disable_html_ns' => true]))->loadHTML($html);
        $this->walk($document, $safe, $unsafe);

        // Second reading without a parser: a marker between "<" and ">" that no safe address explains.
        preg_match_all('/<[^>]*/', $html, $tags);
        preg_match_all('/(?=(<(?:"[^"]*"|\'[^\']*\'|[^"\'>])*+))/', $html, $quotedTags);
        foreach ([...$tags[0], ...$quotedTags[1]] as $tag) {
            foreach ($this->markers($tag) as $index) {
                if (! isset($safe[$index])) {
                    $unsafe[$index] = true;
                }
            }
        }

        // Not in the finished mail: a Markdown link definition is dropped while nothing points to it, and it holds an address.
        return $unsafe + array_diff_key(array_fill_keys(array_keys($this->variables), true), array_flip($this->markers($html)));
    }

    /**
     * @param  array<int, true>  $safe
     * @param  array<int, true>  $unsafe
     */
    private function walk(DOMNode $node, array &$safe, array &$unsafe): void
    {
        if ($node instanceof DOMElement) {
            foreach ($node->attributes as $attribute) {
                $place = strtolower($node->nodeName.' '.$attribute->nodeName);
                foreach ($this->markers($attribute->nodeValue) as $index) {
                    if (in_array($place, ['a href', 'img src'], true) && $this->isTrustedAddress($attribute->nodeValue)
                        || $place === 'a href' && ! $this->linksAreShared && $this->isLinkVariable($this->variables[$index]['path'])) {
                        $safe[$index] = true;
                    } else {
                        $unsafe[$index] = true;
                    }
                }
                // A value with a space in an attribute without quotes.
                foreach ($this->markers($attribute->nodeName) as $index) {
                    $unsafe[$index] = true;
                }
            }
        }
        // Style sheets load addresses, and Outlook reads the HTML of some comments.
        $isPlainText = $node->nodeType === XML_TEXT_NODE && ! in_array(strtolower((string) $node->parentNode?->nodeName), ['style', 'script'], true);
        if ($node->nodeType !== XML_ELEMENT_NODE && ! $node->hasChildNodes() && ! $isPlainText) {
            foreach ($this->markers((string) $node->nodeValue) as $index) {
                $unsafe[$index] = true;
            }
        }
        // Mail programs make a link of an address written in the text.
        if ($isPlainText) {
            preg_match_all('#(?:[a-z][a-z0-9+.-]*://|[a-z0-9-]+\.[a-z]{2,}(?::\d+)?[/?])\S*#i', (string) $node->nodeValue, $addresses);
            foreach ($addresses[0] as $address) {
                foreach ($this->isTrustedAddress($address) ? [] : $this->markers($address) as $index) {
                    if (! $this->isLinkVariable($this->variables[$index]['path'])) {
                        $unsafe[$index] = true;
                    }
                }
            }
        }
        foreach ($node->childNodes ?? [] as $child) {
            $this->walk($child, $safe, $unsafe);
        }
    }

    /**
     * The address of this site, or one that a link variable starts ("{{ panel_url }}/login").
     */
    private function isTrustedAddress(string $address): bool
    {
        $address = trim($address);
        if (preg_match('/^'.$this->token.'(\d+)e(?=$|[\/?#])/', $address, $match)) {
            return $this->variables[(int) $match[1]]['link'] ?? false;
        }

        return str_starts_with($address, rtrim(url('/'), '/').'/');
    }

    private function isLinkVariable(string $path): bool
    {
        $name = strtolower(substr((string) strrchr('.'.$path, '.'), 1));

        return ! Service::isSecretDataKey($name)
            && (in_array($name, self::LINK_VARIABLES, true) || app('extension')->getMailLinkVariables()->containsStrict($name));
    }

    /**
     * @return list<int>
     */
    private function markers(string $text): array
    {
        preg_match_all('/'.$this->token.'(\d+)e/i', $text, $matches);

        return array_map(intval(...), $matches[1]);
    }
}
