<?php

namespace Paymenter\Extensions\Gateways\Orboni;

use App\Enums\InvoiceTransactionStatus;
use App\Helpers\ExtensionHelper;
use App\Models\Invoice;
use App\Models\InvoiceTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * An invoice follows its Orboni session as Orboni has it now (read back,
 * never an event's old copy). The session's id is the transaction's id, so a
 * webhook sent twice, or one beside the buyer's return, changes one
 * transaction:
 *
 * - on its way (confirming on the chain, partly paid, held for the
 *   merchant's review): a processing transaction, and the invoice page waits;
 * - paid in full and final: the transaction succeeds, and Paymenter marks the
 *   invoice paid;
 * - expired with nothing paid: a processing transaction, if one was made,
 *   fails;
 * - money that paid it left the chain: the transaction goes back to
 *   processing (Paymenter has no "unpaid again").
 *
 * The webhook, the buyer's return and {@see Check} all come through
 * {@see follow()}.
 */
class Sync
{
    public const REVERSED = 'checkout.session.payment_reversed';

    public const EXTRA = 'checkout.session.extra_received';

    /** This Paymenter, among every site that uses the same Orboni project. */
    public static function siteKey(): string
    {
        return substr(hash('sha256', rtrim((string) config('app.url'), '/')), 0, 12);
    }

    /**
     * The invoice an event's session was made for, by this site; null for
     * another site's session or a payment link's.
     *
     * @param  array<string, mixed>  $session
     */
    public static function invoiceOf(array $session): ?Invoice
    {
        $reference = (string) ($session['client_reference_id'] ?? '');
        if (preg_match(Api::SESSION_ID, (string) ($session['id'] ?? '')) !== 1 || ! ctype_digit($reference)
            || (string) (((array) ($session['metadata'] ?? []))['paymenter_site'] ?? '') !== self::siteKey()) {
            return null;
        }

        return Invoice::query()->find((int) $reference);
    }

    /** The session {@see decide()} is recording as paid now, to tell a failure after it apart. */
    private static ?string $recording = null;

    /**
     * The session is read from Orboni under a lock on the invoice, so a
     * webhook, the buyer's return and the check at the same moment decide
     * one after the other, each on what Orboni says by then: a read older
     * than what is on record never takes a paid transaction back. Only money
     * that left the chain does (`payment_reversed`, or the session read back
     * as reversed and not paid).
     *
     * Paymenter does what follows a paid invoice (its services renewed or
     * set up, the credit added, the email) once the transaction is saved.
     * When that fails, the payment stays recorded, which a second try cannot
     * change: the merchant is told which invoice to look at, and nothing is
     * thrown. Anything else that fails is thrown, with nothing saved.
     *
     * @throws ApiException Orboni not answering
     * @throws Throwable the database refusing
     */
    public static function follow(Invoice $invoice, string $sessionId, Api $api, string $event = ''): void
    {
        self::$recording = null;
        try {
            DB::transaction(static function () use ($invoice, $sessionId, $api, $event): void {
                $locked = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
                $session = $api->getSession($sessionId);
                if (! self::belongs($locked, $session)) {
                    return;
                }
                $existing = InvoiceTransaction::query()->where('invoice_id', $locked->id)->where('transaction_id', $sessionId)->lockForUpdate()->first();
                self::decide($locked, $session, $existing, $event);
            });
        } catch (ApiException $e) {
            throw $e;
        } catch (Throwable $e) {
            if (self::$recording !== $sessionId || ! self::recorded($invoice, $sessionId)) {
                throw $e;
            }
            Log::error('Orboni: invoice '.$invoice->id.' is paid by session '.$sessionId.' and the payment is recorded, but what Paymenter does once an invoice is paid failed ('.$e::class.': '.$e->getMessage().'). Its services may not be set up or renewed, nor its email sent: check the invoice in the admin.');
        } finally {
            self::$recording = null;
        }
    }

    /** Whether the session's payment is recorded on the invoice as succeeded. */
    public static function recorded(Invoice $invoice, string $sessionId): bool
    {
        return InvoiceTransaction::query()->where('invoice_id', $invoice->id)->where('transaction_id', $sessionId)
            ->where('status', InvoiceTransactionStatus::Succeeded)->exists();
    }

    /** @param  array<string, mixed>  $session */
    private static function belongs(Invoice $invoice, array $session): bool
    {
        $id = (string) ($session['id'] ?? '');
        if (self::invoiceOf($session)?->id !== $invoice->id) {
            Log::warning('Orboni: session '.$id.' is not invoice '.$invoice->id.'\'s; left alone.');

            return false;
        }

        $currency = strtoupper((string) ($session['currency'] ?? ''));
        if ($currency !== strtoupper((string) $invoice->currency_code)) {
            Log::error('Orboni: session '.$id.' is in '.$currency.', invoice '.$invoice->id.' in '.$invoice->currency_code.'; left alone.');

            return false;
        }

        return true;
    }

    /** @param  array<string, mixed>  $session */
    private static function decide(Invoice $invoice, array $session, ?InvoiceTransaction $existing, string $event): void
    {
        $id = (string) $session['id'];
        $status = (string) ($session['status'] ?? '');
        $payment = (string) ($session['payment_status'] ?? '');
        $amount = self::total($session);
        $succeeded = $existing?->status === InvoiceTransactionStatus::Succeeded;

        if ($status === 'complete' && $payment === 'paid') {
            if ($succeeded) {
                if ($event === self::EXTRA) {
                    Log::warning('Orboni: more money arrived after invoice '.$invoice->id.' was paid ('.self::received($session).' in all). Send the difference back from your wallet if the buyer asks.');
                }

                return;
            }
            if ($invoice->remaining <= 0) {
                // Other payments recorded on it already cover it: entered by
                // hand for this same payment, or another payment.
                Log::warning('Orboni: invoice '.$invoice->id.' was already covered by other payments recorded on it when session '.$id.' paid it; this one is recorded too. If one of those was entered by hand for this same payment, delete it; otherwise the buyer paid twice: settle it with them.');
            }
            self::$recording = $id;
            ExtensionHelper::addPayment($invoice->id, Orboni::NAME, $amount, null, $id);
            Log::info('Orboni: invoice '.$invoice->id.' paid by session '.$id.'.');

            return;
        }

        if ($succeeded) {
            if ($event === self::REVERSED || ($session['review_reason'] ?? null) === 'reversed') {
                // Money that paid it left the chain (a reorganisation, a double
                // spend). Paymenter has no "unpaid again": the transaction waits
                // until Orboni shows it paid once more.
                ExtensionHelper::addProcessingPayment($invoice->id, Orboni::NAME, $amount, null, $id);
                Log::error('Orboni: money that paid invoice '.$invoice->id.' left the chain (session '.$id.', '.self::received($session).' still counted). Do not deliver until the Orboni dashboard shows it paid again.');
            }

            return;
        }

        if (in_array($payment, ['processing', 'partially_paid', 'held'], true)) {
            ExtensionHelper::addProcessingPayment($invoice->id, Orboni::NAME, $amount, null, $id);
            if ($payment === 'held') {
                Log::warning('Orboni: invoice '.$invoice->id.': the money is in your wallet but held for your review in the Orboni dashboard (reason: '.($session['review_reason'] ?? '-').'). Accept it there and the invoice is marked paid.');
            } elseif ($payment === 'partially_paid' && $status === 'expired') {
                Log::warning('Orboni: invoice '.$invoice->id.': the payment page closed partly paid ('.self::received($session).' arrived). Settle it with the buyer; Orboni will not complete this payment.');
            }

            return;
        }

        // Not one whose money left the chain: it waits, as the merchant was told.
        if ($status === 'expired' && $payment === 'unpaid' && $existing?->status === InvoiceTransactionStatus::Processing
            && ($session['review_reason'] ?? null) !== 'reversed') {
            ExtensionHelper::addFailedPayment($invoice->id, Orboni::NAME, $amount, null, $id);
        }
    }

    /**
     * The session's total as a decimal in its currency: `amount_due`, which
     * Orboni writes with the currency's own decimals ("25.00", "1500").
     *
     * @param  array<string, mixed>  $session
     */
    private static function total(array $session): string
    {
        $due = $session['amount_due'] ?? null;

        return is_numeric($due) ? (string) $due : Money::major((int) ($session['amount_total'] ?? 0), 2);
    }

    /** @param  array<string, mixed>  $session */
    private static function received(array $session): string
    {
        return ((string) ($session['amount_received'] ?? '0')).' '.strtoupper((string) ($session['currency'] ?? ''));
    }
}
