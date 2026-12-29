<?php
/**
 * NagorikPay webhook callback for ClientExec.
 *
 * NagorikPay POSTs the payment result here. The signature is verified, the
 * transaction is verified server-to-server, and the invoice reference and
 * paid BDT amount are checked before the payment is recorded. Recording is
 * idempotent: a transaction_id that already exists is ignored.
 */
chdir(dirname(__FILE__) . '/../../../');
require_once 'library/CE/Loader.php';
CE_Loader::load('billing/models/Invoice.php');
CE_Loader::load('billing/models/PluginGateway.php');
require_once 'plugins/gateways/nagorikpay/PluginNagorikpay.php';

$raw_body = file_get_contents('php://input');

$plugin = new PluginNagorikpay();
$payment = $plugin->verifyCallback($_POST, $raw_body);

if ($payment) {
    $invoice = new Invoice($payment['invoice_id']);
    if ($invoice->getId()) {
        // Skip if this transaction was already recorded (webhook retries).
        $already = false;
        foreach ($invoice->getTransactions() as $transaction) {
            if ($transaction->getTransactionId() === $payment['transaction_id']) {
                $already = true;
                break;
            }
        }
        if (!$already) {
            $invoice->addTransaction(
                $payment['amount'],
                'NagorikPay payment',
                $payment['transaction_id'],
                'charge'
            );
        }
    }
}

http_response_code(200);
echo 'OK';
