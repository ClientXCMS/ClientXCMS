# Showing typed content in a view

A view shows what a customer, a staff member or an import typed. Choose the output by what the field accepts:

| The field accepts | In the view | What is shown |
|---|---|---|
| Text on one line | `{{ $faq->question }}` | the text as typed |
| Text on several lines | `{{ multiline_text($comment->content) }}` | the text as typed, with its line breaks |
| Formatted content (rich text editor, Markdown turned into HTML) | `{{ rich_text($faq->answer) }}` | the formatting, links and images, without scripts, event attributes, embedded pages, forms or styles |

`rich_text()` and `multiline_text()` exist in core 2.18 and later. Both accept `null` and return an `HtmlString`: write them inside `{{ }}`. A view then needs `{!! !!}` only for the HTML that the code itself produces, such as a rendered view or an icon.

- The type of the field decides, not the person who fills it: a staff member's content follows the same table.
- `class` and `style` attributes are removed from formatted content. Style it from the element around it.
- Formatted content is also cleaned when it is saved, with `app(\App\Services\Content\SafeHtml::class)->sanitize($html)`.
- `php artisan products:audit-descriptions` lists the product descriptions saved by an earlier version whose display in the shop loses a class, a style or an element. It writes nothing.
- Typed content is never compiled: do not pass it to `Blade::render()`.
- Both functions are for the body of an element. In an attribute, write `{{ $value }}`; in a script, `{{ Js::from($value) }}`.

## Supporting earlier versions of the core

Keep a fallback in the model of the extension and call it from the view as `{{ $faq->answerHtml() }}`:

```php
public function answerHtml(): HtmlString
{
    return function_exists('rich_text') ? rich_text($this->answer) : new HtmlString(nl2br(e($this->answer)));
}
```
