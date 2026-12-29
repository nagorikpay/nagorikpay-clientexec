<?php
/**
 * NagorikPay Gateway Plugin for ClientExec
 *
 * Accept payments through NagorikPay (bKash, Nagad, Rocket, Upay and bank).
 * The customer is redirected to the NagorikPay checkout page; ClientExec is
 * notified through a signed webhook (callback.php), and the payment is
 * verified server-to-server before it is applied to the invoice.
 */
require_once 'modules/billing/models/GatewayPlugin.php';

class PluginNagorikpay extends GatewayPlugin
{
    private static $create_url = 'https://secure-pay.nagorikpay.com/api/payment/create';
    private static $verify_url = 'https://api.nagorikpay.com/api/transaction/verify';

    public function getVariables()
    {
        return [
            'Plugin Name' => [
                'type' => 'hidden',
                'description' => 'How ClientExec refers to this plugin (not seen by customers)',
                'value' => 'NagorikPay'
            ],
            'API Key' => [
                'type' => 'password',
                'description' => 'Your NagorikPay brand API key',
                'value' => ''
            ],
            'Webhook Secret' => [
                'type' => 'password',
                'description' => 'Optional. If you generated a webhook secret in NagorikPay, enter it here; otherwise leave blank and the API key is used to verify webhook signatures.',
                'value' => ''
            ],
            'USD Rate' => [
                'type' => 'text',
                'description' => 'USD to BDT conversion rate, used only when the invoice currency is not BDT',
                'value' => '110'
            ],
            'Invoice After Signup' => [
                'type' => 'yesno',
                'description' => 'Select YES if you want an invoice sent to the customer after signup is complete',
                'value' => '1'
            ],
            'Signup Name' => [
                'type' => 'text',
                'description' => 'Select the name to display in the signup process for this payment type',
                'value' => 'NagorikPay'
            ]
        ];
    }

    /**
     * Create a NagorikPay payment and return a redirect form to the
     * NagorikPay checkout page.
     */
    public function singlePayment($params)
    {
        $amount = (float) $params['invoiceTotal'];
        $currency = isset($params['currencytype']) ? $params['currencytype'] : 'BDT';
        $amount_bdt = $this->toBdt($amount, $currency);
        $callback_url = CE_Lib::getSoftwareURL() . '/plugins/gateways/nagorikpay/callback.php';
        $return_url = isset($params['invoiceviewURL']) ? $params['invoiceviewURL'] : CE_Lib::getSoftwareURL();

        $payload = [
            'cus_name' => trim($params['clientFirstName'] . ' ' . $params['clientLastName']),
            'cus_email' => $params['clientEmail'],
            'amount' => round($amount_bdt, 2),
            'success_url' => $return_url,
            'cancel_url' => $return_url,
            'webhook_url' => $callback_url,
            'metadata' => [
                'invoice_id' => (string) $params['invoiceNumber'],
                'amount' => (string) round($amount, 2),
                'currency' => $currency,
                'amount_bdt' => (string) round($amount_bdt, 2)
            ]
        ];

        $response = $this->apiPost(self::$create_url, $payload);
        if (empty($response['payment_url'])) {
            throw new CE_Exception('NagorikPay payment could not be created. Please try again.');
        }

        $url = htmlspecialchars($response['payment_url'], ENT_QUOTES, 'UTF-8');
        return '<form action="' . $url . '" method="get">'
            . '<input type="submit" value="Pay with NagorikPay" />'
            . '</form>'
            . '<script>document.currentScript.previousElementSibling.submit();</script>';
    }

    /**
     * Verify a NagorikPay webhook. Called from callback.php.
     * Returns the verified payment details, or null when the webhook must
     * be ignored. Idempotent: the caller records the transaction_id so a
     * repeated webhook for the same transaction is not applied twice.
     */
    public function verifyCallback($post, $raw_body)
    {
        if (!$this->verifySignature($raw_body)) {
            return null;
        }

        $transaction_id = isset($post['transactionId']) ? $post['transactionId'] : null;
        if (!$transaction_id || !isset($post['status']) || $post['status'] !== 'completed') {
            return null;
        }

        $verified = $this->verifyTransaction($transaction_id);
        if (!$verified || strtolower(isset($verified['status']) ? $verified['status'] : '') !== 'completed') {
            return null;
        }

        $metadata = $this->metadataArray($verified);
        $invoice_id = isset($metadata['invoice_id']) ? (int) $metadata['invoice_id'] : 0;
        $amount = isset($metadata['amount']) ? (float) $metadata['amount'] : 0;
        $amount_bdt = isset($metadata['amount_bdt']) ? (float) $metadata['amount_bdt'] : 0;
        $paid_bdt = isset($verified['amount']) ? (float) $verified['amount'] : 0;

        if (!$invoice_id || $amount <= 0 || $amount_bdt <= 0 || $paid_bdt + 0.01 < $amount_bdt) {
            return null;
        }

        return [
            'invoice_id' => $invoice_id,
            'amount' => $amount,
            'currency' => isset($metadata['currency']) ? $metadata['currency'] : 'BDT',
            'transaction_id' => $transaction_id
        ];
    }

    private function toBdt($amount, $currency)
    {
        if (strtoupper((string) $currency) === 'BDT') {
            return (float) $amount;
        }
        $rate = (float) $this->getVariable('USD Rate');
        return (float) $amount * ($rate > 0 ? $rate : 110);
    }

    private function verifySignature($raw_body)
    {
        $timestamp = $this->header('X-NagorikPay-Timestamp');
        $signature = $this->header('X-NagorikPay-Signature');
        $key = $this->getVariable('Webhook Secret') ?: $this->getVariable('API Key');

        if (!$timestamp || !$signature || !$key || abs(time() - (int) $timestamp) > 300) {
            return false;
        }
        $expected = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $raw_body, $key);
        return hash_equals($expected, $signature);
    }

    private function verifyTransaction($transaction_id)
    {
        $response = $this->apiPost(self::$verify_url, ['transaction_id' => $transaction_id]);
        return isset($response['data']) && is_array($response['data']) ? $response['data'] : null;
    }

    private function metadataArray($verified)
    {
        $metadata = isset($verified['metadata']) ? $verified['metadata'] : [];
        if (is_string($metadata)) {
            $metadata = json_decode($metadata, true);
        }
        return is_array($metadata) ? $metadata : [];
    }

    private function apiPost($url, array $payload)
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'API-KEY: ' . $this->getVariable('API Key')
            ],
            CURLOPT_TIMEOUT => 30
        ]);
        $body = curl_exec($ch);
        curl_close($ch);
        $decoded = json_decode((string) $body, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function header($name)
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        return isset($_SERVER[$key]) ? $_SERVER[$key] : null;
    }
}
