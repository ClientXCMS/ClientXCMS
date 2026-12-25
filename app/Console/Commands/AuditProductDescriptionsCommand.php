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

namespace App\Console\Commands;

use App\Models\Personalization\Translation;
use App\Models\Store\Product;
use App\Services\Content\SafeHtml;
use Illuminate\Console\Command;

class AuditProductDescriptionsCommand extends Command
{
    protected $signature = 'products:audit-descriptions {--chunk=200 : Products read at a time} {--dry-run : Accepted for consistency, the command never writes}';

    protected $description = 'List the product descriptions whose display in the shop loses a style, a class or an element';

    public function handle(SafeHtml $safeHtml): int
    {
        $rows = [];
        $read = 0;
        Product::query()->select(['id', 'name', 'description'])->chunkById(max(1, (int) $this->option('chunk')), function ($products) use ($safeHtml, &$rows, &$read) {
            $translations = Translation::query()->where('model', Product::class)->where('key', 'description')->whereIn('model_id', $products->modelKeys())->orderBy('locale')->get()->groupBy('model_id');
            foreach ($products as $product) {
                $contents = ['-' => $product->description] + ($translations->get($product->id)?->pluck('content', 'locale')->all() ?? []);
                foreach (array_filter($contents, fn (?string $html) => trim((string) $html) !== '') as $locale => $html) {
                    $read++;
                    $removed = $this->removed($html, (string) $safeHtml->sanitize($html));
                    if ($removed !== '') {
                        $rows[] = [$product->id, $product->name, $locale, $removed];
                    }
                }
            }
        });

        if ($rows !== []) {
            $this->table(['Product', 'Name', 'Translation', 'Leaves the display'], $rows);
        }
        $this->info(count($rows)." of {$read} descriptions lose something. Nothing was written.");

        return self::SUCCESS;
    }

    private function removed(string $before, string $after): string
    {
        $kept = $this->markup($after);
        $lost = array_filter(array_map(fn (string $name, int $count) => [$name, $count - ($kept[$name] ?? 0)], array_keys($all = $this->markup($before)), $all), fn (array $item) => $item[1] > 0);

        return implode(', ', array_map(fn (array $item) => "{$item[0]} ({$item[1]})", $lost));
    }

    /** @return array<string, int> how many times each element, "<p>", and each attribute, "class", is used */
    private function markup(string $html): array
    {
        $document = new \DOMDocument;
        $document->loadHTML('<body>'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $names = [];
        foreach ((new \DOMXPath($document))->query('//body//* | //body//@*') as $node) {
            $names[] = $node instanceof \DOMAttr ? $node->nodeName : "<{$node->nodeName}>";
        }

        return array_count_values($names);
    }
}
