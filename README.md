# Orboni for Paymenter

Take crypto for your Paymenter invoices: USDT, USDC, BTC, ETH, SOL, TRX and more, on the networks your buyers use. The money goes straight to the wallets you set in the Orboni dashboard; Orboni never holds it. An invoice is marked paid by itself once the payment is final on the chain.

- The invoice is priced in its own currency (dollars, euros, pounds, yen and more): the buyer sees that total and pays its worth in the coin they pick.
- Pressing Pay again while the payment page is open brings the buyer back to the same page, never a second one.
- A payment that is still confirming, partly paid or held for your review keeps the invoice waiting. It is marked paid only once Orboni says it is paid in full.
- Every 15 minutes the extension records any payment whose webhook did not arrive, and reads recent payments again for money that left the chain.
- Several Paymenter sites can share one Orboni project: each acts only on its own invoices.

Full guide: https://orboni.com/docs/paymenter

## Requirements

- Paymenter 1.4 or later (tested on 1.4.0 and 1.5.9)
- Paymenter's cron line (`php artisan schedule:run` every minute), which Paymenter's own installation sets up
- An Orboni account: https://orboni.com

## Install

1. Copy this `Orboni` folder to `extensions/Gateways/Orboni` in your Paymenter installation. The folder must be named `Orboni`.
2. In Paymenter's admin, go to Extensions → Gateways, add a gateway and choose **Orboni**.
3. In the Orboni dashboard, set the wallets you want to be paid to under Wallets. Then copy a secret key under Developers → API keys. Start with a test key (`sk_test_…`).
4. Paste the key into the gateway's **Secret key**.
5. In the Orboni dashboard, under Developers → Webhooks, add an endpoint at `https://your-paymenter-site.com/extensions/gateways/orboni/webhook`. Choose every event, or at least the `checkout.session.*` ones. Paste the endpoint's signing secret (`whsec_…`) into the gateway's **Webhook signing secret** and save.
6. Pay an invoice with Orboni. On its payment page, while signed in to the Orboni dashboard, press **Simulate payment**: the invoice turns paid. Then switch to your live key and the live endpoint's secret.

## How an invoice moves

| Orboni says | The invoice |
| --- | --- |
| complete, paid | Paid |
| processing (on the chain, not final yet) | Waits: a processing transaction |
| partially_paid | Waits: the payment page asks the buyer for the rest |
| held (for your review in the dashboard) | Waits. Accept the payment in the dashboard and the invoice is paid |
| expired, nothing paid | The processing transaction, if any, fails. The invoice stays unpaid |
| payment_reversed (money that paid it left the chain) | Its transaction goes back to processing, and the log says not to deliver. Paymenter has no "unpaid again", so the invoice still shows paid. Paid in full again: the transaction succeeds again |

Before it changes an invoice, the extension reads the payment back from Orboni. The webhook, the buyer's return and the check can come in any order, or twice, and the result is the same. The session's id is the transaction's id in Paymenter. Every change is written to Paymenter's log, prefixed "Orboni:".

## The check every 15 minutes

The extension adds `orboni-check-payments` to Paymenter's scheduler; `php artisan schedule:list` shows it. Nothing to set up. Each run:

- records the payments of the last three days that Orboni has as paid and Paymenter does not: a webhook lost or refused, an endpoint not set up yet, the database refusing it when it came. The log then says so, so that a webhook that never arrives is noticed;
- reads each payment recorded in the last two days every six hours, for money that left the chain;
- reads each payment still waiting every hour for three days: paid, or its page ran out unpaid.

A payment that cannot be read or recorded is tried again at the next run, and keeps no other waiting.

## Good to know

- The gateway is offered only in a currency Orboni takes now, and for at least $1.
- Refunds: the money is in your wallet, so send it back from there and record the refund in the Orboni dashboard.
- An invoice you marked paid by hand: Orboni's payment is recorded beside yours when it arrives. If you entered a transaction for that same payment, the log says to delete yours; if you only set the status to paid, nothing is said.
- Once an invoice is paid, Paymenter itself sets up or renews its services and sends the email. If that fails (the queue unavailable, say), the payment stays recorded: the log names the invoice, so you can check its services in the admin.
- Keys and signing secrets are stored encrypted by Paymenter and never logged.

## Changelog

- **1.0.2**: A check every 15 minutes records payments whose webhook did not arrive, and finds money that left the chain without its webhook. A webhook the database refused is answered 503, so Orboni sends it again. When Paymenter's own work after a payment fails, the log names the invoice. An invoice marked paid by hand is no longer told to send the money back. The payment is read from Orboni under the invoice's lock.
- **1.0.1**: Pay pressed again sends the buyer to a new payment page when the last one has run out or has under five minutes left, instead of to the old one.
- **1.0.0**: First release.

## Support

The support chat in the Orboni dashboard.

## License

MIT, see LICENSE.
