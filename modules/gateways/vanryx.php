<?php
/**
 * Vanryx WHMCS Payment Gateway Module
 *
 * @package    vanryx-whmcs
 * @author     Vanryx
 * @copyright  Copyright (c) Vanryx 2026
 * @license    MIT
 */

if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}

function vanryx_MetaData()
{
    return array(
        'DisplayName' => 'Vanryx Crypto Payments',
        'APIVersion' => '1.1',
        'DisableLocalCreditCardInput' => true,
        'TokenisedStorage' => false,
    );
}

function vanryx_config()
{
    return array(
        'FriendlyName' => array(
            'Type' => 'System',
            'Value' => 'Vanryx Crypto Payments',
        ),
        'api_key' => array(
            'Type' => 'password',
            'Size' => '50',
            'Description' => 'Enter your Vanryx Merchant API Key.',
        ),
        'webhook_secret' => array(
            'FriendlyName' => 'Webhook HMAC Secret',
            'Type' => 'password',
            'Size' => '64',
            'Description' => 'Required for webhook verification. Enable HMAC webhook signing in your Vanryx merchant settings and paste the signing secret here.',
        ),
        'api_base_url' => array(
            'Type' => 'text',
            'Size' => '50',
            'Default' => 'https://api.vanryx.com/api/v1',
            'Description' => 'Vanryx API Base URL (default: https://api.vanryx.com/api/v1).',
        ),
        'lifetime' => array(
            'Type' => 'text',
            'Size' => '5',
            'Default' => '60',
            'Description' => 'Invoice lifetime in minutes.',
        ),
        'fee_paid_by_payer' => array(
            'Type' => 'dropdown',
            'Options' => array(
                '0' => 'Merchant Pays',
                '1' => 'Payer Pays',
            ),
            'Default' => '0',
            'Description' => 'Determine who covers transaction fees.',
        ),
        'under_paid_coverage' => array(
            'Type' => 'text',
            'Size' => '5',
            'Default' => '0',
            'Description' => 'Under-paid coverage percentage (0-100).',
        ),
        'debug' => array(
            'Type' => 'yesno',
            'Description' => 'Enable debug logging to WHMCS Gateway Log.',
        ),
    );
}

function vanryx_link($params)
{
    $gatewayDisplayName = isset($params['paymentmethod']) && $params['paymentmethod'] !== ''
        ? $params['paymentmethod']
        : 'Vanryx';

    $apiKey = isset($params['api_key']) ? trim((string) $params['api_key']) : '';

    $apiBaseUrl = isset($params['api_base_url']) ? trim((string) $params['api_base_url']) : '';
    if ($apiBaseUrl === '') {
        $apiBaseUrl = 'https://api.vanryx.com/api/v1';
    }
    $apiBaseUrl = rtrim($apiBaseUrl, '/');

    $rawLifetime       = isset($params['lifetime']) ? (int) $params['lifetime'] : 60;
    $lifetime          = $rawLifetime > 0 ? $rawLifetime : 60;
    $feePaidByPayer    = isset($params['fee_paid_by_payer']) ? (int) $params['fee_paid_by_payer'] : 0;
    $underPaidCoverage = isset($params['under_paid_coverage']) ? (int) $params['under_paid_coverage'] : 0;
    $debug             = isset($params['debug']) && $params['debug'] === 'on';

    $invoiceId   = isset($params['invoiceid']) ? (int) $params['invoiceid'] : 0;
    $rawAmount   = isset($params['amount']) ? (float) $params['amount'] : 0.0;
    $amount      = number_format($rawAmount, 2, '.', '');
    $currency    = isset($params['currency']) ? (string) $params['currency'] : '';
    $companyName = isset($params['companyname']) ? (string) $params['companyname'] : 'Invoice';
    $description = isset($params['description']) && $params['description'] !== ''
        ? (string) $params['description']
        : ($companyName . ' - Invoice #' . $invoiceId);
    $returnUrl   = isset($params['returnurl']) ? (string) $params['returnurl'] : '';
    $systemUrl   = isset($params['systemurl']) ? rtrim((string) $params['systemurl'], '/') : '';
    $langPayNow  = isset($params['langpaynow']) && $params['langpaynow'] !== ''
        ? (string) $params['langpaynow']
        : 'Pay Now';

    $clientEmail = isset($params['clientdetails']['email']) ? (string) $params['clientdetails']['email'] : '';

    $callbackUrl = rtrim($systemUrl, '/') . '/modules/gateways/callback/vanryx.php';

    $payload = array(
        'amount'              => $amount,
        'currency'            => $currency,
        'order_id'            => 'Invoice-' . $invoiceId,
        'callback_url'        => $callbackUrl,
        'return_url'          => $returnUrl,
        'description'         => $description,
        'email'               => $clientEmail,
        'lifetime'            => $lifetime,
        'fee_paid_by_payer'   => $feePaidByPayer,
        'under_paid_coverage' => $underPaidCoverage,
    );

    $endpoint = $apiBaseUrl . '/payment/invoice';

    if ($debug) {
        logTransaction($gatewayDisplayName, array('endpoint' => $endpoint, 'payload' => $payload), 'Create Invoice Request');
    }

    $ch = curl_init($endpoint);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'POST');
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    curl_setopt($ch, CURLOPT_HTTPHEADER, array(
        'Merchant-API-Key: ' . $apiKey,
        'Content-Type: application/json',
        'Accept: application/json',
    ));
    curl_setopt($ch, CURLOPT_TIMEOUT, 45);

    $responseRaw = curl_exec($ch);
    $curlError   = curl_error($ch);
    $statusCode  = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($curlError !== '') {
        logTransaction($gatewayDisplayName, array('status_code' => $statusCode, 'error' => $curlError, 'endpoint' => $endpoint), 'API Error: Connection Failed');
        return '<div class="alert alert-danger">Vanryx Payment Error: ' . htmlspecialchars($curlError, ENT_QUOTES, 'UTF-8') . '</div>';
    }

    $responseData = json_decode((string) $responseRaw, true);

    if ($statusCode >= 200 && $statusCode < 300 && isset($responseData['data']['payment_url']) && $responseData['data']['payment_url'] !== '') {
        if ($debug) {
            logTransaction($gatewayDisplayName, array('status_code' => $statusCode, 'response' => $responseData), 'Create Invoice Success');
        }
        $paymentUrl = (string) $responseData['data']['payment_url'];

        $htmlOutput = '<form action="' . htmlspecialchars($paymentUrl, ENT_QUOTES, 'UTF-8') . '" method="GET">';
        $htmlOutput .= '<input type="submit" value="' . htmlspecialchars($langPayNow, ENT_QUOTES, 'UTF-8') . '" class="btn btn-primary" />';
        $htmlOutput .= '</form>';

        return $htmlOutput;
    }

    $errorMessage = isset($responseData['message']) && $responseData['message'] !== ''
        ? (string) $responseData['message']
        : 'Unknown API error occurred.';

    if (isset($responseData['errors']) && is_array($responseData['errors'])) {
        $errMsgs = array();
        foreach ($responseData['errors'] as $field => $errs) {
            if (is_array($errs)) {
                $errMsgs[] = $field . ': ' . implode(', ', $errs);
            }
        }
        if (!empty($errMsgs)) {
            $errorMessage .= ' (' . implode('; ', $errMsgs) . ')';
        }
    }

    logTransaction($gatewayDisplayName, array('status_code' => $statusCode, 'response' => $responseData, 'payload' => $payload), 'API Error: ' . $errorMessage);

    return '<div class="alert alert-danger">Vanryx Payment Error: ' . htmlspecialchars($errorMessage, ENT_QUOTES, 'UTF-8') . '</div>';
}