<?php

namespace Paymenter\Extensions\Gateways\Orboni;

use App\Enums\InvoiceTransactionStatus;
use App\Helpers\ExtensionHelper;
use App\Models\Gateway;
use App\Models\Invoice;
use App\Models\InvoiceTransaction;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Every 15 minutes, from the scheduler Paymenter already runs
 * (`schedule:run`), what the webhook alone would leave undone:
 *
 * - sessions paid in the last three days whose payment is not recorded here
 *   (the webhook lost, refused, or not set up; the database refusing it
 *   when it came) are recorded;
 * - payments recorded in the last two days are read every six hours, for
 *   money that left the chain;
 * - payments waiting (confirming, held for review) are read every hour for
 *   three days: paid, or run out.
 *
 * Each read goes through {@see Sync::follow()}, as the webhook does. A
 * session that fails is tried again at the next run; it keeps no other
 * waiting.
 */
class Check
{
    public const NAME = 'orboni-check-payments';

    private const LISTED_SECONDS = 3 * 86400;

    private const LISTED_PAGES = 3;

    /** A session paid this recently is left to its webhook. */
    private const FRESH_SECONDS = 120;

    private const SETTLED_SECONDS = 2 * 86400;

    private const SETTLED_EVERY = 6 * 3600;

    private const WAITING_SECONDS = 3 * 86400;

    private const WAITING_EVERY = 3600;

    /** Orboni reads of recorded and waiting payments in one run. */
    private const READS = 100;

    public static function schedule(Schedule $schedule): void
    {
        $schedule->call(static fn () => (new self)->run())
            ->name(self::NAME)
            ->everyFifteenMinutes()
            ->withoutOverlapping(30)
            ->onOneServer();
    }

    /** @return array{recorded: int, read: int, failed: int} */
    public function run(): array
    {
        $tally = ['recorded' => 0, 'read' => 0, 'failed' => 0];
        $gateway = Gateway::query()->where('extension', Orboni::NAME)->first();
        if ($gateway === null) {
            return $tally;
        }
        $secret = (string) (ExtensionHelper::settingsToArray($gateway->settings)['secret_key'] ?? '');
        if (preg_match('/^sk_(live|test)_[A-Za-z0-9]+$/', $secret) !== 1) {
            return $tally;
        }
        $api = new Api($secret);

        $this->listed($api, $tally);
        $this->recordedOnes($api, (int) $gateway->id, $tally);

        if ($tally['recorded'] > 0 || $tally['failed'] > 0) {
            Log::info('Orboni check: '.$tally['recorded'].' payment(s) recorded that no webhook had, '.$tally['read'].' read, '.$tally['failed'].' to try again at the next run.');
        }

        return $tally;
    }

    /** @param  array{recorded: int, read: int, failed: int}  $tally */
    private function listed(Api $api, array &$tally): void
    {
        $after = null;
        for ($page = 0; $page < self::LISTED_PAGES; $page++) {
            try {
                $list = $api->listSessions(array_filter([
                    'payment_status' => 'paid',
                    'created' => ['gte' => time() - self::LISTED_SECONDS],
                    'limit' => 100,
                    'starting_after' => $after,
                ], static fn ($value) => $value !== null));
            } catch (ApiException $e) {
                Log::warning('Orboni check: paid sessions could not be listed: '.$e->getMessage());
                $tally['failed']++;

                return;
            }
            $sessions = is_array($list['data'] ?? null) ? $list['data'] : [];
            foreach ($sessions as $session) {
                if (! is_array($session)) {
                    continue;
                }
                $invoice = Sync::invoiceOf($session);
                $id = (string) $session['id'];
                $completed = (int) ($session['completed_at'] ?? 0);
                if ($invoice === null || ($completed > 0 && $completed > time() - self::FRESH_SECONDS) || Sync::recorded($invoice, $id)) {
                    continue;
                }
                if ($this->follow($invoice, $id, $api, $tally) && Sync::recorded($invoice, $id)) {
                    $tally['recorded']++;
                    Cache::put(self::readMark($id), true, self::SETTLED_EVERY);
                    Log::warning('Orboni: invoice '.$invoice->id.' was paid by session '.$id.' and not recorded here until now: its webhook did not arrive or could not be recorded. If no webhook ever arrives, check the endpoint and its signing secret in the Orboni dashboard.');
                }
            }
            $last = end($sessions);
            if (empty($list['has_more']) || ! is_array($last)) {
                return;
            }
            $after = (string) ($last['id'] ?? '');
        }
    }

    /**
     * Recorded payments, for money that left the chain, and waiting ones.
     *
     * @param  array{recorded: int, read: int, failed: int}  $tally
     */
    private function recordedOnes(Api $api, int $gatewayId, array &$tally): void
    {
        $rows = InvoiceTransaction::query()
            ->where('gateway_id', $gatewayId)
            ->where('transaction_id', 'like', 'cs%')
            ->where(static function ($query): void {
                $query->where(static fn ($q) => $q->where('status', InvoiceTransactionStatus::Succeeded)->where('updated_at', '>=', now()->subSeconds(self::SETTLED_SECONDS)))
                    ->orWhere(static fn ($q) => $q->where('status', InvoiceTransactionStatus::Processing)->where('updated_at', '>=', now()->subSeconds(self::WAITING_SECONDS)));
            })
            ->orderBy('updated_at')
            ->get();

        $reads = 0;
        foreach ($rows as $row) {
            $id = (string) $row->transaction_id;
            $mark = self::readMark($id);
            if (preg_match(Api::SESSION_ID, $id) !== 1 || Cache::has($mark)) {
                continue;
            }
            if (++$reads > self::READS) {
                return;
            }
            $invoice = Invoice::query()->find($row->invoice_id);
            if ($invoice === null) {
                continue;
            }
            $every = $row->status === InvoiceTransactionStatus::Succeeded ? self::SETTLED_EVERY : self::WAITING_EVERY;
            if ($this->follow($invoice, $id, $api, $tally)) {
                Cache::put($mark, true, $every);
            }
        }
    }

    /** Set when a session was read, for the time it is not read again. */
    private static function readMark(string $sessionId): string
    {
        return 'orboni:read:'.$sessionId;
    }

    /** @param  array{recorded: int, read: int, failed: int}  $tally */
    private function follow(Invoice $invoice, string $id, Api $api, array &$tally): bool
    {
        $tally['read']++;
        try {
            Sync::follow($invoice, $id, $api);

            return true;
        } catch (Throwable $e) {
            $tally['failed']++;
            Log::warning('Orboni check: invoice '.$invoice->id.', session '.$id.': '.($e instanceof ApiException ? 'Orboni could not be read' : 'could not be recorded').' ('.$e->getMessage().'); tried again at the next run.');

            return false;
        }
    }
}
