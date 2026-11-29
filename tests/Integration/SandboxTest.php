<?php

use Arkhan\Zatca\Onboarding;
use Arkhan\Zatca\Tests\Fixtures\Invoices;
use Arkhan\Zatca\Zatca;

// Runs the whole flow against ZATCA's real developer sandbox with its public test OTP and sample
// taxpayer data. Opt-in, so CI never depends on ZATCA being up: ZATCA_SANDBOX=1 vendor/bin/pest tests/Integration
beforeEach(function () {
    if (! env('ZATCA_SANDBOX')) {
        $this->markTestSkipped('Set ZATCA_SANDBOX=1 to run against ZATCA\'s sandbox.');
    }
});

it('onboards a unit, then issues, reports and clears invoices', function () {
    $onboarding = app(Onboarding::class);

    $onboarding->start('sandbox-1', details(), '123345');
    $unit = $onboarding->complete('sandbox-1', [Invoices::standard(), Invoices::simplified()]);

    $zatca = app(Zatca::class);
    $first = $zatca->issue('sandbox-1', Invoices::simplified());
    $second = $zatca->issue('sandbox-1', Invoices::standard());

    $reported = $zatca->submit($first)->fresh();
    $cleared = $zatca->submit($second)->fresh();

    expect($unit->status)->toBe('active')
        ->and([$first->counter, $second->counter])->toBe([1, 2])
        ->and($second->previous_hash)->toBe($first->hash)
        ->and($reported->status)->toBe('reported')
        ->and($cleared->status)->toBe('cleared')
        ->and($cleared->cleared_xml)->toContain('<cbc:UUID>'.$second->uuid.'</cbc:UUID>');

    $credit = $zatca->submit($zatca->creditNote($reported, [...Invoices::simplified(), 'id' => 'CN-1'], 'Customer returned the pen'))->fresh();
    $debit = $zatca->submit($zatca->debitNote($cleared, [...Invoices::standard(), 'id' => 'DN-1'], 'Delivery charge was not invoiced'))->fresh();

    expect($credit->status)->toBe('reported', json_encode($credit->zatca_response))
        ->and($debit->status)->toBe('cleared', json_encode($debit->zatca_response));

    $renewed = $onboarding->renew('sandbox-1', '123345');
    $afterRenewal = $zatca->submit($zatca->issue('sandbox-1', Invoices::simplified()))->fresh();

    expect($renewed->private_key)->not->toBe($unit->private_key)
        ->and($afterRenewal->status)->toBe('reported', json_encode($afterRenewal->zatca_response));
});

it('accepts a partial refund of one line, and one note covering several invoices', function () {
    $onboarding = app(Onboarding::class);
    $onboarding->start('sandbox-3', details(), '123345');
    $onboarding->complete('sandbox-3', [Invoices::standard(), Invoices::simplified()]);
    $zatca = app(Zatca::class);
    // Only the pen line (102.00 + 15.30 VAT) is refunded.
    $penOnly = fn (array $data) => [...$data,
        'taxTotal' => ['taxAmount' => 15.30, 'subTotals' => [['taxableAmount' => 102.00, 'taxAmount' => 15.30, 'taxCategory' => ['id' => 'S', 'percent' => 15, 'taxScheme' => ['id' => 'VAT']]]]],
        'legalMonetaryTotal' => ['lineExtensionAmount' => 102.00, 'taxExclusiveAmount' => 102.00, 'taxInclusiveAmount' => 117.30, 'prepaidAmount' => 0, 'payableAmount' => 117.30, 'allowanceTotalAmount' => 0],
        'invoiceLines' => [[...$data['invoiceLines'][1], 'id' => 1]],
    ];

    $sale = $zatca->submit($zatca->issue('sandbox-3', [...Invoices::simplified(), 'id' => 'INV-31']))->fresh();
    $partial = $zatca->submit($zatca->creditNote($sale, [...$penOnly(Invoices::simplified()), 'id' => 'CN-31'], 'Customer returned the pen'))->fresh();

    $b2bFirst = $zatca->submit($zatca->issue('sandbox-3', [...Invoices::standard(), 'id' => 'INV-32']))->fresh();
    $b2bSecond = $zatca->submit($zatca->issue('sandbox-3', [...Invoices::standard(), 'id' => 'INV-33']))->fresh();
    $combined = $zatca->submit($zatca->creditNote([$b2bFirst, $b2bSecond], [...$penOnly(Invoices::standard()), 'id' => 'CN-32'], 'Pen price reduced on INV-32 and INV-33'))->fresh();

    expect($partial->status)->toBe('reported', json_encode($partial->zatca_response))
        ->and($combined->status)->toBe('cleared', json_encode($combined->zatca_response))
        ->and($combined->cleared_xml)->toContain('INV-32')->toContain('INV-33');
});

it('keeps the chain going after ZATCA rejects an invoice, as its guideline requires', function () {
    $onboarding = app(Onboarding::class);
    $onboarding->start('sandbox-2', details(), '123345');
    $onboarding->complete('sandbox-2', [Invoices::standard(), Invoices::simplified()]);
    $zatca = app(Zatca::class);
    $wrongTotal = fn (array $data) => array_replace_recursive($data, ['legalMonetaryTotal' => ['taxInclusiveAmount' => 999.99, 'payableAmount' => 999.99]]);

    $rejectedSale = $zatca->submit($zatca->issue('sandbox-2', [...$wrongTotal(Invoices::simplified()), 'id' => 'INV-9']))->fresh();
    $rejectedB2b = $zatca->submit($zatca->issue('sandbox-2', $wrongTotal(Invoices::standard())))->fresh();
    $corrected = $zatca->submit($zatca->issue('sandbox-2', Invoices::standard()))->fresh();
    $cancelled = $zatca->submit($zatca->creditNote($rejectedSale, [...Invoices::simplified(), 'id' => 'CN-9'], 'Cancels INV-9, which ZATCA did not report'))->fresh();

    expect([$rejectedSale->status, $rejectedB2b->status])->toBe(['rejected', 'rejected'])
        ->and($rejectedB2b->zatca_response['validationResults']['errorMessages'][0]['code'])->toBe('BR-CO-15')
        ->and($corrected->previous_hash)->toBe($rejectedB2b->hash)
        ->and($corrected->status)->toBe('cleared', json_encode($corrected->zatca_response))
        ->and($cancelled->status)->toBe('reported', json_encode($cancelled->zatca_response));
});
