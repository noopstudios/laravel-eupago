<?php

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Noop\Eupago\Enums\AttemptStatus;
use Noop\Eupago\Facades\Eupago;
use Noop\Eupago\Models\PaymentAttempt;
use Noop\Eupago\Tests\Fixtures\Order;

// As a host app's tests run: every test wrapped in a transaction that is rolled back afterwards.
uses(DatabaseTransactions::class);

it('ignores the test wrapping transaction but refuses one the application opened', function () {
    config(['eupago.allow_transactions_in_tests' => false]);
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response(['sucesso' => true, 'estado' => 0, 'resposta' => 'OK', 'referencia' => '800000001', 'entidade' => '12345', 'valor' => '12.34000'])]);
    $order = Order::create();

    expect(DB::transactionLevel())->toBe(1)
        ->and(Eupago::multibanco($order, 1234)->status)->toBe(AttemptStatus::Pending)
        ->and(fn () => DB::transaction(fn () => Eupago::multibanco($order, 1500)))->toThrow(LogicException::class);
    Http::assertSentCount(1);
});

it('creates the reference from a job dispatched after commit inside an application transaction', function () {
    config(['eupago.allow_transactions_in_tests' => false]);
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response(['sucesso' => true, 'estado' => 0, 'resposta' => 'OK', 'referencia' => '800000001', 'entidade' => '12345', 'valor' => '12.34000'])]);
    $order = Order::create();

    DB::transaction(function () use ($order) {
        dispatch(fn () => Eupago::multibanco($order, 1234))->afterCommit();

        expect(PaymentAttempt::count())->toBe(0);
    });

    expect(PaymentAttempt::sole()->status)->toBe(AttemptStatus::Pending);
    Http::assertSentCount(1);
});
