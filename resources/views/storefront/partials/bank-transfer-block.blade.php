{{-- The bank-transfer payment block (BankTransferDetails, the same source and wording as the confirmation mail, mail-design.md §6.1.1). ONE copy, used by the order body (full order-received page, account order detail) and by the order-received page after its first hour (SEC-4b.1). $bank: OrderReceivedReader's bank array (rows, deadline_days, instructions). --}}
    <section class="sf-bank-details" aria-labelledby="sf-bank-title">
        <h3 class="sf-section-title" id="sf-bank-title">{{ __('mail.bank_transfer.heading') }}</h3>
        <dl class="sf-bank-rows">
            @foreach ($bank['rows'] as [$caption, $value])
                <div class="sf-bank-row">
                    <dt>{{ $caption }}</dt>
                    <dd>{{ $value }}</dd>
                </div>
            @endforeach
        </dl>
        @if ($bank['deadline_days'] !== null)
            <p class="sf-bank-deadline">{{ __('mail.bank_transfer.deadline', ['days' => $bank['deadline_days']]) }}</p>
        @endif
        @if ($bank['instructions'] !== null)
            <p class="sf-bank-instructions">{{ $bank['instructions'] }}</p>
        @endif
    </section>
