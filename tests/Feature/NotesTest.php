<?php

use Arkhan\Zatca\Models\Invoice;
use Arkhan\Zatca\Models\Unit;
use Arkhan\Zatca\Tests\Fixtures\Invoices;
use Arkhan\Zatca\Tests\Fixtures\TestCertificate;
use Arkhan\Zatca\Zatca;

beforeEach(function () {
    Unit::create([
        'unit' => 'pos-1', 'environment' => 'sandbox', 'status' => 'active',
        'private_key' => TestCertificate::privateKey(),
        'compliance_certificate' => 'c', 'compliance_secret' => 's', 'compliance_request_id' => '1',
        'certificate' => TestCertificate::make()->getRawCertificate(), 'secret' => 'production-secret',
    ]);
    $this->zatca = app(Zatca::class);
});

it('reads an invoice\'s number, kind and type from its signed XML', function () {
    $simplified = $this->zatca->issue('pos-1', [...Invoices::simplified(), 'id' => 'INV-100']);
    $standard = $this->zatca->issue('pos-1', Invoices::standard());

    expect($simplified->number())->toBe('INV-100')
        ->and($simplified->isStandard())->toBeFalse()
        ->and($simplified->documentType())->toBe('invoice')
        ->and($standard->isStandard())->toBeTrue();
});

it('issues a credit note against a simplified invoice, in the same chain', function () {
    $original = $this->zatca->issue('pos-1', [...Invoices::simplified(), 'id' => 'INV-100']);

    $note = $this->zatca->creditNote($original, [...Invoices::simplified(), 'id' => 'CN-1'], 'Customer returned the pen');

    $xml = xpath($note->xml);
    expect($note->counter)->toBe(2)
        ->and($note->previous_hash)->toBe($original->hash)
        ->and($note->documentType())->toBe('credit')
        ->and($note->isStandard())->toBeFalse()
        ->and($xml->evaluate('string(//cbc:InvoiceTypeCode)'))->toBe('381')
        ->and($xml->evaluate('string(//cac:BillingReference//cbc:ID)'))->toBe('INV-100')
        ->and($xml->evaluate('string(//cac:PaymentMeans/cbc:InstructionNote)'))->toBe('Customer returned the pen');
});

it('issues a debit note against a standard invoice', function () {
    $original = $this->zatca->issue('pos-1', [...Invoices::standard(), 'id' => 'INV-200']);

    $note = $this->zatca->debitNote($original, [...Invoices::standard(), 'id' => 'DN-1'], 'Delivery charge was not invoiced');

    expect($note->documentType())->toBe('debit')
        ->and($note->isStandard())->toBeTrue()
        ->and(xpath($note->xml)->evaluate('string(//cbc:InvoiceTypeCode)'))->toBe('383')
        ->and(xpath($note->xml)->evaluate('string(//cac:BillingReference//cbc:ID)'))->toBe('INV-200');
});

it('routes notes like their original: reporting for simplified, clearance for standard', function () {
    $fake = Zatca::fake();
    $simplified = $this->zatca->issue('pos-1', Invoices::simplified());
    $standard = $this->zatca->issue('pos-1', Invoices::standard());

    $credit = $this->zatca->submit($this->zatca->creditNote($simplified, Invoices::simplified(), 'Refund'))->fresh();
    $debit = $this->zatca->submit($this->zatca->debitNote($standard, Invoices::standard(), 'Extra charge'))->fresh();

    $fake->assertReported($credit);
    $fake->assertCleared($debit);
});

it('needs a reason for every note', function () {
    $original = $this->zatca->issue('pos-1', Invoices::simplified());

    $this->zatca->creditNote($original, Invoices::simplified(), '  ');
})->throws(InvalidArgumentException::class, 'A credit or debit note needs a reason (ZATCA rule KSA-10).');

it('refuses a note against a standard invoice ZATCA rejected, since it never became a tax invoice', function () {
    $original = $this->zatca->issue('pos-1', Invoices::standard());
    $original->update(['status' => 'rejected']);

    $this->zatca->creditNote($original, Invoices::standard(), 'Refund');
})->throws(InvalidArgumentException::class, 'was not cleared by ZATCA, so it is not a tax invoice; correct it with a new invoice, not a note.');

it('cancels a rejected simplified invoice with a credit note, as ZATCA allows (guideline, page 77)', function () {
    $original = $this->zatca->issue('pos-1', [...Invoices::simplified(), 'id' => 'INV-7']);
    $original->update(['status' => 'rejected']);

    $note = $this->zatca->creditNote($original, [...Invoices::simplified(), 'id' => 'CN-7'], 'Cancels INV-7, which ZATCA did not report');

    expect(xpath($note->xml)->evaluate('string(//cac:BillingReference//cbc:ID)'))->toBe('INV-7');
});

it('credits several invoices with one note, referencing each of them (ZATCA detailed guidelines, 4.3)', function () {
    $first = $this->zatca->issue('pos-1', [...Invoices::simplified(), 'id' => 'INV-1']);
    $second = $this->zatca->issue('pos-1', [...Invoices::simplified(), 'id' => 'INV-2']);

    $note = $this->zatca->creditNote([$first, $second], [...Invoices::simplified(), 'id' => 'CN-1'], 'Volume discount for November');

    $xml = xpath($note->xml);
    expect($xml->evaluate('count(//cac:BillingReference)'))->toBe(2.0)
        ->and($xml->evaluate('string(//cac:BillingReference[1]//cbc:ID)'))->toBe('INV-1')
        ->and($xml->evaluate('string(//cac:BillingReference[2]//cbc:ID)'))->toBe('INV-2')
        ->and($note->isStandard())->toBeFalse();
});

it('refuses a note without an original invoice (VAT Implementing Regulations, article 54)', function () {
    $this->zatca->creditNote([], Invoices::simplified(), 'Refund');
})->throws(InvalidArgumentException::class, 'A credit or debit note must reference at least one original invoice.');

it('refuses a note over invoices of different units, since a note joins one unit\'s chain', function () {
    Unit::where('unit', 'pos-1')->firstOrFail()->replicate()->fill(['unit' => 'pos-2'])->save();
    $first = $this->zatca->issue('pos-1', Invoices::simplified());
    $second = $this->zatca->issue('pos-2', Invoices::simplified());

    $this->zatca->creditNote([$first, $second], Invoices::simplified(), 'Refund');
})->throws(InvalidArgumentException::class, 'The original invoices of one note must all come from the same unit.');

it('refuses a note over standard and simplified invoices together, since a note takes its originals\' kind', function () {
    $standard = $this->zatca->issue('pos-1', Invoices::standard());
    $simplified = $this->zatca->issue('pos-1', Invoices::simplified());

    $this->zatca->creditNote([$standard, $simplified], Invoices::standard(), 'Refund');
})->throws(InvalidArgumentException::class, 'The original invoices of one note must all be standard or all simplified.');

it('refuses a note when any of its standard originals was rejected', function () {
    $cleared = $this->zatca->issue('pos-1', Invoices::standard());
    $rejected = $this->zatca->issue('pos-1', Invoices::standard());
    $rejected->update(['status' => 'rejected']);

    $this->zatca->creditNote([$cleared, $rejected], Invoices::standard(), 'Refund');
})->throws(InvalidArgumentException::class, 'was not cleared by ZATCA, so it is not a tax invoice');

it('keeps the invoice\'s other payment details on a note', function () {
    $original = $this->zatca->issue('pos-1', Invoices::simplified());

    $note = $this->zatca->creditNote($original, [...Invoices::simplified(), 'paymentMeans' => ['code' => '42']], 'Refund to bank');

    expect(xpath($note->xml)->evaluate('string(//cac:PaymentMeans/cbc:PaymentMeansCode)'))->toBe('42')
        ->and(Invoice::count())->toBe(2);
});
