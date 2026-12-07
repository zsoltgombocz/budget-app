<?php

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Exceptions\Handler;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;

it('reports the same error at most 20 times a day', function (): void {
    $handler = resolve(ExceptionHandler::class);
    assert($handler instanceof Handler);

    $reported = 0;
    $handler->reportable(function (RuntimeException $e) use (&$reported): bool {
        $reported++;

        return false;
    });

    $sameError = fn (): RuntimeException => new RuntimeException('Boom');

    foreach (range(1, 25) as $attempt) {
        report($sameError());
    }

    expect($reported)->toBe(20);

    $this->travel(1)->day();
    report($sameError());

    expect($reported)->toBe(21);
});

it('does not report tampered Livewire requests from scanners', function (): void {
    $handler = resolve(ExceptionHandler::class);
    assert($handler instanceof Handler);

    expect($handler->shouldReport(new CannotUpdateLockedPropertyException('register')))->toBeFalse()
        ->and($handler->shouldReport(new RuntimeException('Boom')))->toBeTrue();
});
