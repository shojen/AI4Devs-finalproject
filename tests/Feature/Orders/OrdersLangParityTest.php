<?php

use Illuminate\Support\Arr;

// Story 0055 amendment 6 -- no generic en/es parity test existed for lang/*/orders.php (only the
// topbar one did), and this story appends four key groups to a file five sibling stories also write.

test('lang/en/orders.php and lang/es/orders.php carry exactly the same keys', function () {
    $en = array_keys(Arr::dot(require lang_path('en/orders.php')));
    $es = array_keys(Arr::dot(require lang_path('es/orders.php')));

    expect(array_values(array_diff($en, $es)))->toBe([])
        ->and(array_values(array_diff($es, $en)))->toBe([]);
});

test('the screen-copy groups this story owns exist and no shipped group was renamed or removed', function () {
    $keys = array_keys(Arr::dot(require lang_path('en/orders.php')));

    foreach (['statuses.pending', 'payment_statuses.paid', 'transitions.same_status', 'cancellation.blocked', 'flag_reasons.mixed_basket', 'refunds.invalid_payment_state', 'errors.order_not_editable'] as $shipped) {
        expect($keys)->toContain($shipped);
    }

    foreach (['index.summary', 'index.empty', 'index.flagged', 'index.flagged_generic', 'detail.back_to_list', 'detail.tax_unresolved', 'detail.action_not_allowed'] as $owned) {
        expect($keys)->toContain($owned);
    }
});

// Story 0084 (Phase 3 red step): the two refusal messages of MarkOrderAsPaid and the three
// OrderPaymentType labels. The refusals must NOT interpolate the order number -- an
// unauthorized-then-state-refused actor must learn nothing, and a static string cannot leak an
// identifier. The type labels are plain nouns and interpolate nothing either.
test('the orders.payment keys exist in both locales, are non-empty and interpolate nothing', function (string $locale, string $key) {
    $messages = require lang_path($locale.'/orders.php');
    $message = Arr::get($messages, $key);

    expect($message)->toBeString()->not->toBe('')
        ->and($message)->not->toContain(':');
})->with(function () {
    foreach (['en', 'es'] as $locale) {
        foreach (['payment.already_paid', 'payment.cancelled_blocked', 'payment.out_of_date', 'payment.refunded_blocked', 'payment.types.transfer', 'payment.types.card', 'payment.types.paypal'] as $key) {
            yield "$locale $key" => [$locale, $key];
        }
    }
});

test('the four orders.payment refusal messages differ from each other within each locale', function (string $locale) {
    $messages = require lang_path($locale.'/orders.php');
    $refusals = array_map(fn (string $key): string => Arr::get($messages, 'payment.'.$key), ['already_paid', 'cancelled_blocked', 'out_of_date', 'refunded_blocked']);

    expect(array_unique($refusals))->toHaveCount(4);
})->with(['en', 'es']);

test('the three orders.payment.types labels differ from each other within each locale', function (string $locale) {
    $types = Arr::get(require lang_path($locale.'/orders.php'), 'payment.types');

    expect(array_keys($types))->toContain('transfer', 'card', 'paypal')
        ->and(array_unique(array_values($types)))->toHaveCount(count($types));
})->with(['en', 'es']);

// Story 0085 (D-5) -- the copy of the "Mark as paid" control on the list and the detail. Red step: the ten
// keys do not exist yet. The placeholder sets are written out literally, per key, and must be identical in
// both locales: a translator who drops or renames :number would otherwise ship a broken sentence.
dataset('mark_as_paid_copy_keys', [
    'payment.action' => ['payment.action', []],
    'payment.dialog_heading' => ['payment.dialog_heading', []],
    'payment.dialog_body_collect' => ['payment.dialog_body_collect', ['number']],
    'payment.dialog_amount_due' => ['payment.dialog_amount_due', []],
    'payment.dialog_issue_notice' => ['payment.dialog_issue_notice', []],
    'payment.settled' => ['payment.settled', ['number', 'status']],
    'payment.info_partial' => ['payment.info_partial', ['date', 'type']],
    'payment.info_partial_by' => ['payment.info_partial_by', ['date', 'type', 'user']],
    'payment.dialog_confirm' => ['payment.dialog_confirm', []],
    'payment.dialog_dismiss' => ['payment.dialog_dismiss', []],
    'payment.marked' => ['payment.marked', ['number']],
    'payment.info' => ['payment.info', ['date', 'type']],
    'payment.info_by' => ['payment.info_by', ['date', 'type', 'user']],
    'payment.not_found' => ['payment.not_found', []],
]);

test('each mark-as-paid copy key exists in both locales as a non-empty string with exactly the expected placeholders', function (string $key, array $placeholders) {
    foreach (['en', 'es'] as $locale) {
        $message = Arr::get(require lang_path($locale.'/orders.php'), $key);

        expect($message)->toBeString()->not->toBe('');

        preg_match_all('/:([a-z_]+)/i', $message, $found);
        $actual = array_values(array_unique($found[1]));
        sort($actual);
        $expected = $placeholders;
        sort($expected);

        expect($actual)->toBe($expected, "$locale $key placeholders");
    }
})->with('mark_as_paid_copy_keys');

test('each mark-as-paid copy key is translated, not copied, between en and es', function (string $key) {
    $en = Arr::get(require lang_path('en/orders.php'), $key);
    $es = Arr::get(require lang_path('es/orders.php'), $key);

    expect($en)->toBeString()->and($es)->toBeString()->and($es)->not->toBe($en);
})->with([
    'payment.action', 'payment.dialog_heading', 'payment.dialog_body_collect', 'payment.dialog_amount_due', 'payment.dialog_issue_notice',
    'payment.dialog_confirm', 'payment.dialog_dismiss', 'payment.marked', 'payment.settled', 'payment.info', 'payment.info_by',
    'payment.info_partial', 'payment.info_partial_by', 'payment.not_found', 'payment.out_of_date', 'payment.refunded_blocked',
]);

// Story 0106a (T-33, FD-14) -- the keys the shortcut removed are gone from both locales, `payment.nothing_outstanding` was
// never added, and no view or class still references a removed key (a dead key would keep this parity test meaningless).
test('the removed orders.payment keys do not exist in either locale and nothing under app/ or resources/views references them', function (string $key) {
    foreach (['en', 'es'] as $locale) {
        expect(Arr::has(require lang_path($locale.'/orders.php'), $key))->toBeFalse("$locale still has $key");
    }

    $pattern = '/orders\.'.preg_quote($key, '/').'[\'"]/';

    foreach ([app_path(), resource_path('views')] as $root) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
            if (! in_array($file->getExtension(), ['php'], true)) {
                continue;
            }

            expect(preg_match($pattern, (string) file_get_contents($file->getPathname())))->toBe(0, $file->getPathname().' references orders.'.$key);
        }
    }
})->with(['payment.dialog_body', 'payment.dialog_amount', 'payment.nothing_outstanding']);

test('the dashboard income_hint is translated and says income is counted once invoices are collected (FD-12)', function () {
    $en = Arr::get(require lang_path('en/dashboard.php'), 'sales.kpi.income_hint');
    $es = Arr::get(require lang_path('es/dashboard.php'), 'sales.kpi.income_hint');

    expect($en)->toBe('Income is counted once invoices are collected')
        ->and($es)->toBeString()->not->toBe($en)->toContain('factura');
});

// Story 0106 -- the new payment status label exists in both locales.
test('the partially_paid payment status label exists in both locales and differs from the other labels', function (string $locale) {
    $labels = Arr::get(require lang_path($locale.'/orders.php'), 'payment_statuses');

    expect($labels['partially_paid'])->toBeString()->not->toBe('')
        ->and(array_count_values($labels)[$labels['partially_paid']])->toBe(1);
})->with(['en', 'es']);

// Story 0109c (T-13): the regenerate, out-of-date and refund-limit copy exists in both locales, with the same
// placeholders, and none of it is a bare key echoed back.
test('the orders.invoicing and orders.refunds keys of story 0109c exist in both locales with the same placeholders (T-13)', function (string $key) {
    $placeholders = function (?string $message): array {
        preg_match_all('/:[a-z_]+/', (string) $message, $matches);
        sort($matches[0]);

        return $matches[0];
    };

    $english = Arr::get(require lang_path('en/orders.php'), $key);
    $spanish = Arr::get(require lang_path('es/orders.php'), $key);

    expect($english)->toBeString()->not->toBe('')
        ->and($spanish)->toBeString()->not->toBe('')
        ->and($placeholders($spanish))->toBe($placeholders($english))
        ->and(__('orders.'.$key, [], 'en'))->toBe($english)
        ->and(__('orders.'.$key, [], 'es'))->toBe($spanish);
})->with([
    'invoicing.out_of_date',
    'invoicing.ask_regenerate',
    'invoicing.regenerate',
    'invoicing.needs_create',
    'invoicing.needs_collect',
    'invoicing.regenerate_title',
    'invoicing.regenerate_voids',
    'invoicing.regenerate_collected',
    'invoicing.regenerate_uncollected',
    'invoicing.regenerate_warning',
    'invoicing.regenerated',
    'refunds.selected_total',
    'refunds.max_refundable',
    'refunds.reduce_units',
]);

test('the story 0109c placeholders are the ones the screen passes (T-13)', function () {
    $english = require lang_path('en/orders.php');

    expect($english['invoicing']['regenerate_title'] ?? '')->toContain(':number')
        ->and($english['invoicing']['regenerate_voids'] ?? '')->toContain(':count')->toContain(':voided')
        ->and($english['invoicing']['regenerate_collected'] ?? '')->toContain(':amount')
        ->and($english['invoicing']['regenerate_uncollected'] ?? '')->toContain(':amount')
        ->and($english['refunds']['reduce_units'] ?? '')->toContain(':max');
});
