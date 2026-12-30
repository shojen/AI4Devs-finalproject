<?php

// Story 0106a (T-8, T-9a, T-24, T-25, T-26, T-31, FD-8, FD-9) -- who may use the shortcut and who is shown its button.
// The action needs `orders.edit` + `invoices.collect` (the `markPaid` gate) and, only when an invoice must be issued,
// `invoices.create`; both callers' `canMarkPaid` mirror exactly that (Q-P2-2 (b)).

use App\Livewire\Orders\Index;
use App\Livewire\Orders\Show;
use App\Models\Invoice;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Invoices\Numbering;
use Tests\Support\Orders\MarkAsPaidUi;
use Tests\Support\Orders\OrdersUi;
use Tests\Support\Orders\Shortcut;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
    Shortcut::prepare();
});

/**
 * Whether the button is offered, written out literally per permission set and situation (never derived from the rule).
 * Situations 1, 2 and 10 need an invoice issued; 3 and 4 do not; 5-9 are never offered.
 *
 * @return array<string, array<int, bool>>
 */
function gateVisibilityTable(): array
{
    $issuing = [1 => true, 2 => true, 3 => true, 4 => true, 5 => false, 6 => false, 7 => false, 8 => false, 9 => false, 10 => true];
    $notIssuing = [1 => false, 2 => false, 3 => true, 4 => true, 5 => false, 6 => false, 7 => false, 8 => false, 9 => false, 10 => false];
    $none = array_fill(1, 10, false);

    return [
        'edit + collect + create' => $issuing,
        'edit + collect' => $notIssuing,
        'edit only' => $none,
        'collect only' => $none,
        'Super Admin' => $issuing,
    ];
}

/**
 * @return array<string, list<string>>
 */
function gatePermissionSets(): array
{
    return [
        'edit + collect + create' => ['orders.view', 'orders.edit', 'invoices.collect', 'invoices.create'],
        'edit + collect' => ['orders.view', 'orders.edit', 'invoices.collect'],
        'edit only' => ['orders.view', 'orders.edit'],
        'collect only' => ['orders.view', 'invoices.collect'],
        'Super Admin' => [],
    ];
}

function gateSignIn(string $set): User
{
    $actor = $set === 'Super Admin' ? OrdersUi::superAdmin() : MarkAsPaidUi::actor(gatePermissionSets()[$set]);
    test()->actingAs($actor);

    return $actor;
}

// T-8
test('edit + collect + create settles situation 1; edit + collect settles 3 and 4; a Super Admin settles 1 (T-8)', function (string $set, int $situation) {
    gateSignIn($set);
    $order = Shortcut::situation($situation);

    Shortcut::run($order);

    expect($order->fresh()->payment_status->value)->toBe('paid');
})->with([
    'edit + collect + create, situation 1' => ['edit + collect + create', 1],
    'edit + collect, situation 3' => ['edit + collect', 3],
    'edit + collect, situation 4' => ['edit + collect', 4],
    'Super Admin, situation 1' => ['Super Admin', 1],
]);

// T-9a
test('both callers show the button exactly as the FD-8 expression says, for every situation and permission set, and agree row for row (T-9a)', function (string $set, int $situation) {
    gateSignIn($set);
    $visible = gateVisibilityTable()[$set][$situation];
    $order = Shortcut::situation($situation);

    $show = Livewire::test(Show::class, ['order' => $order]);
    $index = Livewire::test(Index::class);
    $row = collect($index->instance()->orders)->firstWhere('id', $order->id);

    expect($show->instance()->canMarkPaid)->toBe($visible)
        ->and($row['canMarkPaid'])->toBe($visible)
        ->and(OrdersUi::present($show->html(), 'mark-as-paid'))->toBe($visible)
        ->and(OrdersUi::present($index->html(), 'mark-as-paid-'.$order->id))->toBe($visible);
})->with(function () {
    foreach (array_keys(gatePermissionSets()) as $set) {
        foreach (range(1, 10) as $situation) {
            yield "$set / situation $situation" => [$set, $situation];
        }
    }
});

// T-24
test('without orders.edit or without invoices.collect the shortcut is refused before any state read, with one warning logged against the order (T-24)', function (array $permissions) {
    Log::spy();
    $actor = $permissions === [] ? User::factory()->create() : Numbering::actingWith(...$permissions);
    $this->actingAs($actor);
    // A cancelled order: a state-first implementation would answer with a ValidationException, not an AuthorizationException.
    $order = Shortcut::situation(7);

    expect(fn () => Shortcut::run($order))->toThrow(AuthorizationException::class);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'Privileged action refused'
            && $context['actor_id'] === $actor->id
            && $context['ability'] === 'markPaid'
            && $context['target_type'] === 'order'
            && $context['target_id'] === $order->id)
        ->once();
})->with([
    'edit only' => [['orders.edit']],
    'collect only' => [['invoices.collect']],
    'view only' => [['orders.view']],
    'none' => [[]],
]);

test('a guest is refused and logged with a null actor (T-24)', function () {
    Log::spy();
    $order = Shortcut::situation(1);

    expect(fn () => Shortcut::run($order))->toThrow(AuthorizationException::class);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $context['actor_id'] === null && $context['ability'] === 'markPaid' && $context['target_id'] === $order->id)
        ->once();
});

// T-25
test('a direct action call by edit + collect without create is refused for situations 1 and 2, logged as create on an invoice, and writes nothing (T-25)', function (int $situation) {
    Log::spy();
    $actor = Shortcut::actor('orders.edit', 'invoices.collect');
    $order = Shortcut::situation($situation);
    $before = Shortcut::invoiceRows($order);

    expect(fn () => Shortcut::run($order))->toThrow(AuthorizationException::class);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $context['actor_id'] === $actor->id && $context['ability'] === 'create' && $context['target_type'] === 'invoice')
        ->once();
    expect(Shortcut::invoiceRows($order))->toBe($before)
        ->and($order->fresh()->payment_status->value)->toBe('pending_payment');
})->with([1, 2]);

test('a forged markAsPaid on the list with a crafted order id by edit + collect without create is refused, logged and writes nothing (T-25)', function () {
    Log::spy();
    $actor = gateSignIn('edit + collect');
    $order = Shortcut::situation(1);
    $this->withoutExceptionHandling();

    $component = Livewire::test(Index::class)->call('confirmMarkAsPaid', $order->id);

    $component->assertSet('showMarkPaidConfirm', false);
    expect(fn () => $component->call('markAsPaid'))->toThrow(AuthorizationException::class);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $context['actor_id'] === $actor->id && $context['ability'] === 'create' && $context['target_type'] === 'invoice')
        ->once();
    expect(Invoice::query()->where('order_id', $order->id)->count())->toBe(0);
});

test('a forged markAsPaid on the detail by edit + collect without create is refused, logged and writes nothing (T-25)', function () {
    Log::spy();
    $actor = gateSignIn('edit + collect');
    $order = Shortcut::situation(1);
    $this->withoutExceptionHandling();

    $component = Livewire::test(Show::class, ['order' => $order])->set('showMarkPaidConfirm', true);

    expect(fn () => $component->call('markAsPaid'))->toThrow(AuthorizationException::class);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $context['actor_id'] === $actor->id && $context['ability'] === 'create' && $context['target_type'] === 'invoice')
        ->once();
    expect(Invoice::query()->where('order_id', $order->id)->count())->toBe(0);
});

// T-26
test('on the list a refused or racing mark toasts the first validation message and a tampered id the not-found message (T-26)', function () {
    gateSignIn('edit + collect + create');
    $order = Shortcut::situation(9);

    $component = Livewire::test(Index::class)->call('confirmMarkAsPaid', $order->id)->call('markAsPaid');

    $component->assertDispatched('toast-show', dataset: ['variant' => 'danger'], slots: ['text' => __('orders.payment.out_of_date')]);

    $component->call('confirmMarkAsPaid', 'not-a-uuid')->call('markAsPaid');
    $component->assertDispatched('toast-show', dataset: ['variant' => 'danger'], slots: ['text' => __('orders.payment.not_found')]);
    expect(Invoice::query()->where('order_id', $order->id)->whereNotNull('collected_at')->count())->toBe(0);
});

test('on the detail a refused mark lands in the payment error slot with the first validation message (T-26)', function () {
    gateSignIn('edit + collect + create');
    $order = Shortcut::situation(1);
    $component = Livewire::test(Show::class, ['order' => $order])->call('confirmMarkAsPaid');
    Shortcut::interleave(fn () => DB::table('orders')->where('id', $order->id)->update(['status' => 'cancelled']));

    $component->call('markAsPaid')->assertHasErrors(['payment']);

    expect($component->html())->toContain(e(__('orders.payment.cancelled_blocked')));
});

// T-31
test('re-seeding leaves Administrator holding invoices.collect and invoices.create, and keeps the shortcut working for it (T-31, FD-9)', function () {
    $this->seed(RolePermissionSeeder::class);
    $administrator = Role::findByName('Administrator');

    expect($administrator->hasPermissionTo('invoices.collect'))->toBeTrue()
        ->and($administrator->hasPermissionTo('invoices.create'))->toBeTrue()
        ->and($administrator->hasPermissionTo('orders.edit'))->toBeTrue();

    $user = User::factory()->create();
    $user->assignRole('Administrator');
    $this->actingAs($user);
    Shortcut::run(Shortcut::situation(1));
});

test('a hand-made role holding only orders.edit sees no button on either screen and is refused (T-31, FD-9)', function () {
    $role = Role::findOrCreate('Order clerk', 'web');
    $role->givePermissionTo(['orders.view', 'orders.edit']);
    $user = User::factory()->create();
    $user->assignRole($role);
    $this->actingAs($user);
    $order = Shortcut::situation(3);

    $show = Livewire::test(Show::class, ['order' => $order]);
    $index = Livewire::test(Index::class);

    expect(OrdersUi::present($show->html(), 'mark-as-paid'))->toBeFalse()
        ->and(OrdersUi::present($index->html(), 'mark-as-paid-'.$order->id))->toBeFalse()
        ->and(fn () => Shortcut::run($order))->toThrow(AuthorizationException::class);
});
