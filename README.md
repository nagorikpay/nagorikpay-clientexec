<p align="center"><img src="https://raw.githubusercontent.com/nagorikpay/nagorikpay/main/assets/logo.png" alt="NagorikPay" width="340" /></p>

# NagorikPay ClientExec Module

Accept payments in [ClientExec](https://www.clientexec.com) through [NagorikPay](https://nagorikpay.com) (bKash, Nagad, Rocket, Upay and bank).

## Installation

1. Copy the `plugins/gateways/nagorikpay` folder from this repository into your ClientExec installation at `plugins/gateways/nagorikpay`.
2. In ClientExec Admin, go to **Settings > Plugins > Payment Processors**, find **NagorikPay** and enable it.

## Configuration

| Field | Description |
| --- | --- |
| API Key | Your NagorikPay brand API key |
| Webhook Secret | Optional; enter it if you generated one in NagorikPay, otherwise the API key verifies signatures |
| USD Rate | USD to BDT conversion rate for non-BDT invoices |

The webhook endpoint is `plugins/gateways/nagorikpay/callback.php` on your ClientExec domain; the module sends it to NagorikPay automatically with each payment.

## How it works

- The customer chooses NagorikPay at checkout and is redirected to the NagorikPay payment page to pay with bKash, Nagad, Rocket, Upay or bank.
- NagorikPay sends a signed webhook back to your billing system.
- The module verifies the webhook signature (HMAC-SHA256), verifies the transaction server-to-server with NagorikPay, and checks that the invoice reference and paid BDT amount match before applying the payment.
- Non-BDT invoices are converted using the configured USD rate.
- Webhook retries are safe: the same transaction is never applied twice.

> Please test in a sandbox/staging environment before using in production.

## Support

- Website: https://nagorikpay.com
- Email: support@nagorikpay.com
- Developer docs: https://nagorikpay.com/developers
