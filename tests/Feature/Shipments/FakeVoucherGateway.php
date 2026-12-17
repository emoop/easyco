<?php

namespace Tests\Feature\Shipments;

use Closure;
use EasyCo\Shipping\Carrier\CourierCredentials;
use EasyCo\Shipping\Carrier\CreatedShipment;
use EasyCo\Shipping\Carrier\LabelDocument;
use EasyCo\Shipping\Carrier\ShipmentOutcome;
use EasyCo\Shipping\Carrier\ShipmentRequest;
use EasyCo\Shipping\Contracts\ShipmentVoucherGateway;
use LogicException;

/** A courier's voucher gateway that never touches a network: it answers from queues and records what it was asked. */
final class FakeVoucherGateway implements ShipmentVoucherGateway
{
    /** @var list<ShipmentRequest> */
    public array $creates = [];

    /** @var list<array{reference: string, prefix: ?string}> */
    public array $finds = [];

    /** @var list<string> */
    public array $cancels = [];

    /** @var list<array{reference: string, format: string, prefix: ?string}> */
    public array $labels = [];

    /** Called inside create(), before the answer: for asserting what the database holds at that moment. */
    public ?Closure $onCreate = null;

    /** @var list<ShipmentOutcome|Closure|\Throwable> */
    private array $createAnswers = [];

    /** @var list<ShipmentOutcome> */
    private array $findAnswers = [];

    /** @var list<ShipmentOutcome> */
    private array $cancelAnswers = [];

    /** @var list<ShipmentOutcome> */
    private array $labelAnswers = [];

    public function answerCreate(ShipmentOutcome|Closure|\Throwable $answer): self
    {
        $this->createAnswers[] = $answer;

        return $this;
    }

    public function answerFind(ShipmentOutcome $answer): self
    {
        $this->findAnswers[] = $answer;

        return $this;
    }

    public function answerCancel(ShipmentOutcome $answer): self
    {
        $this->cancelAnswers[] = $answer;

        return $this;
    }

    public function answerLabel(ShipmentOutcome $answer): self
    {
        $this->labelAnswers[] = $answer;

        return $this;
    }

    /** A successful create answer for the request it is given, with the given parcel ids. @param list<string> $parcelIds */
    public static function created(array $parcelIds = ['1234567890'], string $requestId = 'REQ-1'): Closure
    {
        return static fn (ShipmentRequest $request): ShipmentOutcome => ShipmentOutcome::ok(
            200,
            new CreatedShipment($request->carrierCode, $request->idempotencyReference, $requestId, $parcelIds[0], $parcelIds),
            $parcelIds,
            null,
            ['reference' => $request->idempotencyReference],
            ['status' => 200, 'id' => $requestId, 'parcels' => array_map(static fn (string $id): array => ['id' => $id], $parcelIds)],
        );
    }

    public static function pdf(): ShipmentOutcome
    {
        return ShipmentOutcome::ok(200, null, [], new LabelDocument("%PDF-1.4\nfake"));
    }

    public function create(ShipmentRequest $request, CourierCredentials $credentials): ShipmentOutcome
    {
        $this->creates[] = $request;

        if ($this->onCreate !== null) {
            ($this->onCreate)($request);
        }

        $answer = array_shift($this->createAnswers) ?? throw new LogicException('FakeVoucherGateway has no create answer queued.');

        if ($answer instanceof \Throwable) {
            throw $answer;
        }

        return $answer instanceof Closure ? $answer($request) : $answer;
    }

    public function findByReference(string $reference, CourierCredentials $credentials, ?string $prefix = null): ShipmentOutcome
    {
        $this->finds[] = ['reference' => $reference, 'prefix' => $prefix];

        return array_shift($this->findAnswers) ?? throw new LogicException('FakeVoucherGateway has no find answer queued.');
    }

    public function cancel(string $parcelId, CourierCredentials $credentials): ShipmentOutcome
    {
        $this->cancels[] = $parcelId;

        return array_shift($this->cancelAnswers) ?? throw new LogicException('FakeVoucherGateway has no cancel answer queued.');
    }

    public function label(string $parcelId, CourierCredentials $credentials, string $format = 'pdf'): ShipmentOutcome
    {
        throw new LogicException('The service asks for the label of the whole request.');
    }

    public function labelForReference(string $reference, CourierCredentials $credentials, string $format = 'pdf', ?string $prefix = null): ShipmentOutcome
    {
        $this->labels[] = ['reference' => $reference, 'format' => $format, 'prefix' => $prefix];

        return array_shift($this->labelAnswers) ?? throw new LogicException('FakeVoucherGateway has no label answer queued.');
    }
}
