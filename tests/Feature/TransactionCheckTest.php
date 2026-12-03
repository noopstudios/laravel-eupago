<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Noop\Eupago\Enums\AttemptStatus;
use Noop\Eupago\Facades\Eupago;
use Noop\Eupago\Models\PaymentAttempt;
use Noop\Eupago\Tests\Fixtures\Order;

beforeEach(function () {
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response(['sucesso' => true, 'estado' => 0, 'resposta' => 'OK', 'referencia' => '800000001', 'entidade' => '12345', 'valor' => '12.34000'])]);
});

it('allows a request inside a transaction in tests by default', function () {
    $attempt = DB::transaction(fn () => Eupago::multibanco(Order::create(), 1234));

    expect($attempt->status)->toBe(AttemptStatus::Pending);
});

it('refuses a request inside a transaction when transactions are not allowed in tests', function () {
    config(['eupago.allow_transactions_in_tests' => false]);
    $order = Order::create();

    expect(fn () => DB::transaction(fn () => Eupago::multibanco($order, 1234)))->toThrow(LogicException::class)
        ->and(PaymentAttempt::count())->toBe(0);
    Http::assertNothingSent();

    expect(Eupago::multibanco($order, 1234)->status)->toBe(AttemptStatus::Pending);
});
