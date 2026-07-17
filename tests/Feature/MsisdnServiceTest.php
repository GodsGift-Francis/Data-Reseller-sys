<?php

declare(strict_types=1);

use App\Models\Network;
use App\Services\MsisdnService;

beforeEach(fn () => $this->svc = new MsisdnService());

it('normalises every real-world form of a Ghana number to E.164', function (string $raw, string $expected) {
    expect($this->svc->normalise($raw))->toBe($expected);
})->with([
    ['0244123456', '+233244123456'],
    ['244123456', '+233244123456'],
    ['+233244123456', '+233244123456'],
    ['233 24 412 3456', '+233244123456'],
    ['00233244123456', '+233244123456'],
    ['+2330244123456', '+233244123456'],   // trunk zero left in after +233
    ['024-412-3456', '+233244123456'],
]);

it('rejects anything that is not a Ghana number', function (string $raw) {
    expect($this->svc->normalise($raw))->toBe('');
})->with([
    ['0104123456'],      // NDC 10, not allocated
    ['024412345'],       // 8 digits
    ['02441234567'],     // 10 digits
    ['0000000000'],
    ['123456789'],
    ['2500000'],         // a price, not a number
    [''],
]);

it('routes a number to the right network by its NDC', function () {
    Network::create(['code' => 'mtn', 'name' => 'MTN', 'msisdn_prefixes' => ['24', '54']]);
    Network::create(['code' => 'telecel', 'name' => 'Telecel', 'msisdn_prefixes' => ['20', '50']]);

    expect(Network::forMsisdn('+233244123456')?->code)->toBe('mtn')
        ->and(Network::forMsisdn('+233201234567')?->code)->toBe('telecel')
        ->and(Network::forMsisdn('+233301234567'))->toBeNull();   // fixed line, no data bundles
});
