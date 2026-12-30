# Blade / Livewire Output Encoding

Rules governing where server data may be interpolated in this repo's Blade views, established by the
Phase 4 audit of task 0006 (the Users list/editor UI) — this repo's first screen that renders a
per-row action carrying a record identifier.

The short version: **`{{ }}` is the right default and it is used everywhere in this repo, but it is
an *HTML* escaper. It does not make a value safe in the one non-HTML context this codebase now has —
the inside of a `wire:*` / `x-on:*` directive value, which is JavaScript.**

## Table of Contents

- [`{{ }}` inside a `wire:` directive is not escaping — it is an injection sink](#--inside-a-wire-directive-is-not-escaping--it-is-an-injection-sink)
- [The client can rewrite any public property that is not `#[Locked]`, including the one feeding the loop](#the-client-can-rewrite-any-public-property-that-is-not-locked-including-the-one-feeding-the-loop)
- [A layout slot is echoed unescaped](#a-layout-slot-is-echoed-unescaped--its-body-must-be-encoded-where-it-is-written)
- [Plain text derived from HTML is still output-escaped by the caller](#plain-text-derived-from-html-is-still-output-escaped-by-the-caller)
- [Block-level tags are replaced before `strip_tags()`, and the regex is bounded](#block-level-tags-are-replaced-before-strip_tags-and-the-regex-is-bounded)
- [A badge component forwards `$attributes`, so callers pass only static or UUID-derived hooks](#a-badge-component-forwards-attributes-so-callers-pass-only-static-or-uuid-derived-hooks)
- [Chart payloads and sr-only tables are plain text](#chart-payloads-and-sr-only-tables-are-plain-text-story-0086)
- [What is already safe and needs no change](#what-is-already-safe-and-needs-no-change)

## `{{ }}` inside a `wire:` directive is not escaping — it is an injection sink

The Users list renders a per-row edit action by interpolating the row's id into the directive value:

```blade
{{-- resources/views/livewire/users.blade.php --}}
<flux:button wire:click="openEditModal('{{ $user['id'] }}')">
```

This reads like a safe Blade echo. It is not, and the reason is worth internalising because the same
shape will recur on every future module screen (products, blog, orders):

1. **Livewire hands the attribute value to a JavaScript evaluator.** `wire:<event>` is rewritten to
   `x-on:<event>` and evaluated as JS — verified in the installed vendor build:

   ```js
   // vendor/livewire/livewire/dist/livewire.esm.js — js/directives/wire-wildcard.js
   let attribute = directive.rawName.replace("wire:", "x-on:");
   // ...
   evaluateActionExpression(el, expression, { scope: { $event: e } });
   ```

   `evaluateActionExpression()` calls `Alpine.evaluateRaw()`, which compiles the string with
   `new AsyncFunction`. Before that, `contextualizeExpression()` lifts quoted string literals out
   with `/(["'`])(?:(?!\1)[^\\]|\\.)*\1/g` and re-inserts them verbatim — so a quote that closes the
   literal early leaves the remainder as executable code.

2. **Blade's escaping is undone by the HTML parser before Livewire ever sees the value.** `{{ }}` is
   `e()` → `htmlspecialchars(..., ENT_QUOTES)`, so `'` becomes `&#039;` (confirmed:
   `e("x') + alert(1) + ('")` → `x&#039;) + alert(1) + (&#039;`). But the browser decodes entities in
   attribute values, so `el.getAttribute('wire:click')` returns the `'` back. **The escaping buys
   exactly nothing in this context.**

Today this is not exploitable: `$user['id']` is a UUIDv7 produced by `HasUuids`, `id` is absent from
`App\Models\User`'s `#[Fillable]`, and nothing in the app writes it. The same holds for this repo's
older instance of the pattern, `wire:click="confirmDelete({{ $passkey['id'] }})"` in
`resources/views/livewire/settings/security.blade.php`, whose value is a `bigint` by array shape.
Both are safe **by the type of what happens to be interpolated**, which is not a control — it is a
coincidence that the next screen may not reproduce.

✅ Good — encode for the JavaScript context with `@js()`, which is safe in both contexts at once:

```blade
<flux:button wire:click="openEditModal(@js($user['id']))">
```

`@js()` is `Illuminate\Support\Js::from()`, which JSON-encodes with
`JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT` — every quote, angle bracket and
ampersand leaves as a `\uXXXX` escape *inside* the JS string literal, so no input can terminate it,
and the HTML-entity round-trip cannot resurrect one.

❌ Bad — hand-quoting a value whose safety rests on it happening to be a UUID today:

```blade
{{-- anti-pattern — the quotes are yours, so any quote in the value is the attacker's --}}
<flux:button wire:click="openEditModal('{{ $user['id'] }}')">
<flux:button wire:click="rename('{{ $product['slug'] }}')">   {{-- and this one is genuinely exploitable --}}
```

**Rule: never hand-write quotes around an interpolated value inside a `wire:*`, `x-on:*` or `x-`
attribute. Use `@js(...)` for every argument, unconditionally — including ids you believe are
machine-generated.** The reviewer should not have to trace a value's provenance to judge a template.

**Flux component that Flux does not pre-compile (e.g. a `<flux:button>` with a dynamic `:icon`):** the
tag is compiled as a normal Blade component, where a bare `@js(...)` inside an attribute is *not*
compiled and reaches the browser verbatim. Use the encoder `@js()` calls, inside an echo:

```blade
{{-- resources/views/livewire/orders.blade.php (story 0109a) --}}
<flux:button :icon="$sendIcon" wire:click="confirmSendInvoices({{ \Illuminate\Support\Js::from($order['id']) }})">
```

The compiled attribute is `'confirmSendInvoices('.e(\Illuminate\Support\Js::from(...)).')'`; `Js` is
`Htmlable`, so `e()` returns its `toHtml()` unchanged and the value leaves `JSON_HEX`-encoded
(`x'<y` renders as `'x\u0027\u003Cy'`) — equivalent to `@js()`, and it satisfies the rule above.
Never write the quotes yourself in this case either.

## The client can rewrite any public property that is not `#[Locked]`, including the one feeding the loop

`App\Livewire\Users\Index::$users` is a plain `public array` — server-built by `loadUsers()`, never
bound with `wire:model`, and therefore easy to read as server-controlled. It is not. Livewire's
`updates` payload can set **any** public property that lacks `#[Locked]`, with no `wire:model` in the
DOM required; the repo's own test suite uses exactly that mechanism:

```php
// tests/Feature/Users/IndexRenderingTest.php
Livewire::test(Index::class)
    ->set('users', [])
    ->assertSee('No users found.');
```

The snapshot checksum protects the *server's* state from tampering; the `updates` diff is
client-supplied by design, and `#[Locked]` is the only thing that refuses it. So a client can inject
arbitrary rows into `$users` and have the view render them — which is what turns the sink above from
"unreachable" into "reachable, but only by the session that supplies it" (self-XSS; Livewire's CSRF
token plus the snapshot checksum keep it from being driven cross-user).

Two consequences to carry forward:

- **A server-derived property that the client never needs to write should be `#[Locked]`**, the same
  rule already recorded for `$editingUserId` / `$deletingUserId` in
  [livewire-authorization.md](livewire-authorization.md). `$deletingUserName` qualified and **now
  carries `#[Locked]`** (task 0006 audit, F3): the delete-confirmation modal's whole job is naming the
  account about to be removed, and that name must not be desyncable from the locked id it belongs to.

  **`$users` is now `#[Locked]` too (task 0015, finding F4).** Through task 0006 it was deliberately
  left unlocked as an accepted residual — display-only, since every method that mutates or discloses
  (`openEditModal()`, `confirmDelete()`, `deleteUser()`, `save()`) re-reads its target with
  `User::findOrFail()`, and `usersSummary()` is its own query, so no authorization or persistence
  decision has ever read `$users`; tampering only rewrote the attacker's own rendered rows, and
  self-XSS is closed by the `@js()` rule above. That reasoning still holds — what changed is the
  verdict on the cost, which is what the residual traded against: `->set('users', [])` throws on a
  locked property, and two tests used it, one of them
  (`tests/Feature/Users/IndexRenderingTest.php`'s empty-state case) with no other mechanism available.
  Both were rewritten rather than dropped, so the residual is closed at no loss of coverage — see
  [livewire-authorization.md](livewire-authorization/locked-properties.md#every-server-derived-property-is-locked-not-just-the-ids).

  > Note for anyone reading this section as history: the "every mutating **and disclosing** method
  > re-authorizes" clause above was **aspirational** when it was written. The three openers carried no
  > authorization at all until task 0015 (finding F7) added it. The sentence is true now; it was a
  > statement about intent then, and that is worth knowing before trusting a similar clause on a page
  > written during an audit.
- **Read authoritative values from the model, not from a client-writable array.** The edit modal's
  pending-address notice used to re-derive its value out of `$users` — this is the anti-pattern, and
  it is **no longer present in the repo** (task 0006 audit, F2):

  ```blade
  {{-- anti-pattern — removed from resources/views/livewire/users.blade.php --}}
  $editingPendingEmail = $editingUserId !== null
      ? (collect($users)->firstWhere('id', $editingUserId)['pendingEmail'] ?? null)
      : null;
  ```

  `openEditModal()` already did an authoritative `User::findOrFail($userId)`, so the fix was to read
  the value there into a locked property — trustworthy and non-stale — instead of backing it out of
  `$users`, which was a display-integrity regression for no gain:

  ```php
  // app/Livewire/Users/Index.php
  #[Locked]
  public ?string $editingPendingEmail = null;

  public function openEditModal(string $userId): void
  {
      $target = User::findOrFail($userId);
      // ...
      $this->editingPendingEmail = $target->pending_email;
  }
  ```

  The view now reads `$editingPendingEmail` directly. A property introduced this way must be reset
  everywhere its siblings are — here both `openCreateModal()` and `closeModal()` — or the previous
  target's address leaks into the next modal opening.

## A layout slot is echoed unescaped — its body must be encoded where it is written

Story 0057a's topbar renders each screen's title and subtitle from Livewire named slots (`<x-slot:heading>` / `<x-slot:subheading>`), which `layouts/app/sidebar.blade.php` echoes with `{{ $heading }}`. A slot is a `ComponentSlot`, which implements `Htmlable`, so that echo does **not** escape it again: the slot body is a captured Blade fragment, and the encoding happens once, **inside the fragment, where the value is written**. That is safe today because every slot body uses `{{ }}` — including the one user-controlled value, the customer detail screen's `{{ $this->customer->name }}`, pinned by a Feature test with a `<b>` in the name.

**Rule: a slot body must contain only `{{ }}` (or `__()` output through it) — never `{!! !!}` and never a value built from user input outside `{{ }}`.** The layout's echo is not a second line of defence, so a `{!! !!}` slot body would be a direct stored-XSS sink.

## Plain text derived from HTML is still output-escaped by the caller

Story 0082's `GetLatestBlogPosts` returns a `description` derived from a blog body by **strip-then-decode** (`strip_tags()`, then `html_entity_decode()`): an encoded `&lt;script&gt;` in the body comes out as the literal text `<script>`. That is correct *text*, and a live tag the moment it is echoed raw.

**Rule: the output of strip-then-decode is plain text, never HTML. The caller renders it with `{{ }}` — never `{!! !!}`, `x-html` or a raw `wire:ignore` binding — and the action's docblock says so** ([`GetLatestBlogPosts`](../../app/Actions/Dashboard/GetLatestBlogPosts.php)). The action cannot escape for the caller, because the escaping context belongs to the view. Reversing the order (decode, then strip) is the bug: it turns an encoded tag into a real one and then keeps it.

## Block-level tags are replaced before `strip_tags()`, and the regex is bounded

Story 0083 changed `GetLatestBlogPosts::describe()` so a block-level tag (`p`, `div`, `h1-h6`, `li`, `ul`, `ol`, `br`, `blockquote`, table parts) becomes one space before `strip_tags()`; without it `<p>one</p><p>two</p>` glued into `onetwo`. Inline tags add nothing (`<b>wor</b>ld` stays `world`). This is a **presentation fix, not a sanitizer**: the derived string is still plain text that is only ever rendered with `{{ }}` (rule above), and that is the only reason leaving it unsanitized is safe. The pattern is `</?(?:p|div|…)\b[^>]*>` with the `i` flag, applied to the first 2000 characters only (`mb_substr` runs first): a single negated character class followed by a literal `>` has no nested quantifier, so it cannot backtrack catastrophically, and the capped input bounds the work anyway. Keep both properties if the list grows.

## A badge component forwards `$attributes`, so callers pass only static or UUID-derived hooks

[`<x-order-status-badge>`](../../resources/views/components/order-status-badge.blade.php), [`<x-payment-status-badge>`](../../resources/views/components/payment-status-badge.blade.php) and [`<x-blog-status-badge>`](../../resources/views/components/blog-status-badge.blade.php) spread `{{ $attributes }}` onto the badge, which is how a caller adds its `data-test` hook. `{{ $attributes }}` escapes attribute values, so a forwarded value is not an injection by itself; the risk is a caller passing something attacker-controlled or an unvalidated `class`/`wire:` expression. Today every caller passes a static string or a hook built from a UUID row id (`dashboard-blog-status-{{ $row['id'] }}`). The order badge renders an unknown status string escaped (`{{ $case?->label() ?? $status }}`) with a zinc fallback, and the payment badge does the same instead of printing a lang key.

## Chart payloads and sr-only tables are plain text (story 0086)

The sales card passes data to Chart.js and to screen readers without any HTML sink. [`sales-overview.blade.php`](../../resources/views/livewire/dashboard/sales-overview.blade.php) writes the chart config as a `{{ }}`-escaped JSON attribute on a hidden `data-config` element (read with `JSON.parse`; the same payload travels in the `sales-overview-updated` event), and the two sr-only tables print labels and money through `{{ }}`. Chart.js draws labels and tooltips on the canvas, and `sales-chart.js` has no `innerHTML`, `x-html` or string-built markup. The values are server-formatted dates, `OrderStatus` labels and translations, never user content. A new chart or table must keep the same shape: scalar payloads, escaped attributes, no `{!! !!}`.

## What is already safe and needs no change

Recorded so a future audit does not re-litigate them:

- **Every user-controlled value rendered as HTML text goes through `{{ }}`.** No `{!! !!}` exists
  anywhere in `resources/views/livewire/users.blade.php` or
  `resources/views/layouts/app/sidebar.blade.php`. The Flux components consuming user data escape
  too — `flux:avatar` emits initials via `{{ $initials ?? $slot }}` and the alt text via
  `alt="{{ $alt ?? $name }}"`.
- **Translation calls never take user data as the key.** User data reaches `__()` only through the
  `:placeholder` replacement array (`__('Edit :name', ['name' => $user['name']])`), whose result is
  then `{{ }}`-escaped. A user-controlled *key* would let a caller select an arbitrary translation
  string; a user-controlled *replacement* is inert. Note the key itself is **not** always a literal
  and does not need to be — what matters is its provenance. Three non-literal forms exist and all
  three are safe because every input is developer-authored: a concatenated catalog value
  (`__('users.statuses.'.$this->value)` in `App\Enums\UserStatus`, and the composed
  `roles.modules.*` / `roles.actions.*` labels in `resources/views/livewire/roles.blade.php`), and —
  since task 0013 — a **fully variable** key read straight from config
  (`__($item['label'])` / `__($group['heading'])` in
  `resources/views/components/sidebar-nav.blade.php`, whose values come from `config/modules.php`).
  The rule to apply when adding a fourth: the key may be computed, but every term it is computed from
  must come from code, config, or a seeded catalog — never from a request, a database column an
  administrator can edit, or a route parameter.
- **The `wire:ignore.self` inside `flux:modal` is vendor-owned and scoped to the `<dialog>`
  element's own attributes**, not its children — it does not shield any interpolated content from
  Livewire's DOM handling.
- **`@close="closeModal"` works despite having no `()`.** Flux rewrites the attribute to
  `wire:close`, and `contextualizeExpression()` prefixes bare identifiers with `$wire.`, after which
  Alpine auto-invokes the returned function. This is the same pattern already in
  `resources/views/livewire/settings/security.blade.php`; it is not a silently-dead handler.

_Last updated: 2026-12-30 — Story 0115: the badge section covers `<x-payment-status-badge>`; the rest is current from story 0109a._

_Earlier revision notes: [security--blade-livewire-output-encoding.md](../history/security--blade-livewire-output-encoding.md)._
