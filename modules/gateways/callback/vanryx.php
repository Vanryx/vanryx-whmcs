<?php
/**
 * Vanryx WHMCS Webhook / Callback Handler
 *
 * @package    vanryx-whmcs
 * @author     Vanryx
 * @copyright  Copyright (c) Vanryx 2026
 * @license    MIT
 */

require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/../../../includes/functions.php';
require_once __DIR__ . '/../../../includes/gatewayfunctions.php';
require_once __DIR__ . '/../../../includes/invoicefunctions.php';

$gatewayModuleName = 'vanryx';

$gatewayParams = getGatewayVariables($gatewayModuleName);
if (!isset($gatewayParams['type']) || empty($gatewayParams['type'])) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(array('status' => 'error', 'message' => 'Gateway module not active'));
    exit;
}

$rawPayload = (string) file_get_contents('php://input');

$webhookSecret = trim((string) ($gatewayParams['webhook_secret'] ?? ''));
if ($webhookSecret === '') {
    logTransaction($gatewayModuleName, array('raw_payload' => $rawPayload), 'Webhook HMAC Secret Not Configured');
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(array('status' => 'error', 'message' => 'Webhook HMAC secret not configured'));
    exit;
}

$incomingSignature = '';

$serverKeys = array(
    'HTTP_X_VANRYX_SIGNATURE',
    'HTTP_X_SIGNATURE',
    'HTTP_X_WEBHOOK_SIGNATURE',
);
foreach ($serverKeys as $key) {
    if (isset($_SERVER[$key]) && trim((string) $_SERVER[$key]) !== '') {
        $incomingSignature = trim((string) $_SERVER[$key]);
        break;
    }
}

if ($incomingSignature === '' && function_exists('getallheaders')) {
    $headers = getallheaders();
    if (is_array($headers)) {
        $headerMap = array();
        foreach ($headers as $hName => $hVal) {
            $headerMap[strtolower($hName)] = $hVal;
        }
        $targetHeaders = array('x-vanryx-signature', 'x-signature', 'x-webhook-signature');
        foreach ($targetHeaders as $tHeader) {
            if (isset($headerMap[$tHeader]) && trim((string) $headerMap[$tHeader]) !== '') {
                $incomingSignature = trim((string) $headerMap[$tHeader]);
                break;
            }
        }
    }
}

if ($incomingSignature === '') {
    logTransaction($gatewayModuleName, array('raw_payload' => $rawPayload), 'Missing Webhook HMAC Signature');
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(array('status' => 'error', 'message' => 'Missing HMAC signature'));
    exit;
}

if (stripos($incomingSignature, 'sha256=') === 0) {
    $incomingSignature = substr($incomingSignature, 7);
}

$expected = hash_hmac('sha256', $rawPayload, $webhookSecret);
if (!hash_equals($expected, strtolower($incomingSignature))) {
    logTransaction($gatewayModuleName, array('raw_payload' => $rawPayload), 'Invalid Webhook HMAC Signature');
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(array('status' => 'error', 'message' => 'Invalid HMAC signature'));
    exit;
}

$data = json_decode($rawPayload, true);

if (!is_array($data) || empty($data)) {
    logTransaction($gatewayModuleName, array('raw' => $rawPayload), 'Empty Webhook Payload');
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(array('status' => 'error', 'message' => 'Empty or invalid JSON payload'));
    exit;
}

$event         = isset($data['event']) ? (string) $data['event'] : (isset($data['status']) ? (string) $data['status'] : '');
$invoiceStatus = isset($data['invoice_status']) ? (string) $data['invoice_status'] : '';
$orderIdRaw    = isset($data['order_id']) ? $data['order_id'] : (isset($data['data']['order_id']) ? $data['data']['order_id'] : '');
$trackId       = isset($data['track_id']) ? (string) $data['track_id'] : (isset($data['data']['track_id']) ? (string) $data['data']['track_id'] : '');

$txData = isset($data['transaction']) && is_array($data['transaction']) ? $data['transaction'] : (isset($data['data']['transaction']) && is_array($data['data']['transaction']) ? $data['data']['transaction'] : array());

$txId = isset($txData['tx_id']) ? (string) $txData['tx_id'] : (isset($txData['hash']) ? (string) $txData['hash'] : (isset($data['tx_id']) ? (string) $data['tx_id'] : ($trackId !== '' ? $trackId : 'vanryx_' . substr(hash('sha256', $rawPayload), 0, 24))));

$invoiceId = $orderIdRaw;
if (is_string($invoiceId) && strpos($invoiceId, 'Invoice-') === 0) {
    $invoiceId = substr($invoiceId, strlen('Invoice-'));
}
$invoiceId = (int) $invoiceId;

if ($invoiceId <= 0) {
    logTransaction($gatewayModuleName, $data, 'Webhook Error: Invalid or Missing Invoice ID');
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(array('status' => 'error', 'message' => 'Invalid invoice ID'));
    exit;
}

$invoiceId = checkCbInvoiceID($invoiceId, $gatewayModuleName);

logTransaction($gatewayModuleName, array_merge($data, array('raw_payload' => $rawPayload)), 'Callback Received: ' . $event);

$isConfirmed = (
    $event === 'transaction.confirmed' ||
    $event === 'Confirmed' ||
    $event === 'Overpaid' ||
    $invoiceStatus === 'Confirmed' ||
    $invoiceStatus === 'Overpaid'
);

$adminUser = '';
if (class_exists('\WHMCS\Database\Capsule')) {
    $adminUser = (string) \WHMCS\Database\Capsule::table('tbladmins')->where('disabled', 0)->orderBy('id', 'asc')->value('username');
}

if ($isConfirmed) {
    $coin        = isset($data['payment_currency']) ? (string) $data['payment_currency'] : (isset($txData['currency']) ? (string) $txData['currency'] : (isset($data['coin']) ? (string) $data['coin'] : 'USDT'));
    $network     = isset($txData['network']) ? (string) $txData['network'] : (isset($data['network']) ? (string) $data['network'] : $coin);
    
    if (trim($network) === '' || strcasecmp(trim($network), trim($coin)) === 0) {
        $whmcsTransId = $invoiceId . ' (' . strtoupper($coin) . ')';
    } else {
        $whmcsTransId = $invoiceId . ' (' . strtoupper($coin) . '-' . strtoupper($network) . ')';
    }
    if ($invoiceId <= 0 && $txId !== '') {
        $whmcsTransId = $txId;
    }

    checkCbTransID($whmcsTransId);

    $invoiceAmount  = isset($data['amount']) ? (float) $data['amount'] : (isset($data['data']['amount']) ? (float) $data['data']['amount'] : 0.0);
    $currency       = isset($data['currency']) ? (string) $data['currency'] : (isset($data['data']['currency']) ? (string) $data['data']['currency'] : 'USD');
    $expectedCrypto = isset($data['amount_due']) ? (float) $data['amount_due'] : (isset($data['expected_amount']) ? (float) $data['expected_amount'] : 0.0);
    $cryptoPaid     = isset($data['amount_paid']) ? (float) $data['amount_paid'] : (isset($txData['sent_amount']) ? (float) $txData['sent_amount'] : (isset($txData['amount_paid']) ? (float) $txData['amount_paid'] : 0.0));
    $excessCrypto   = isset($data['excess_amount']) ? (float) $data['excess_amount'] : (isset($data['data']['excess_amount']) ? (float) $data['data']['excess_amount'] : 0.0);
    $paymentFee     = isset($txData['service_fee']) ? (float) $txData['service_fee'] : (isset($data['service_fee']) ? (float) $data['service_fee'] : 0.0);

    if ($invoiceAmount <= 0) {
        $invoiceDetails = localAPI('GetInvoice', array('invoiceid' => $invoiceId), $adminUser);
        if (is_array($invoiceDetails) && isset($invoiceDetails['total'])) {
            $invoiceAmount = (float) $invoiceDetails['total'];
        }
    }

    $isOverpaid = ($invoiceStatus === 'Overpaid' || $event === 'Overpaid' || $excessCrypto > 0);
    $excessFiat = 0.0;
    $amountPaid = $invoiceAmount > 0 ? $invoiceAmount : ($cryptoPaid > 0 ? $cryptoPaid : 0.0);

    if ($isOverpaid && $expectedCrypto > 0 && $excessCrypto > 0 && $invoiceAmount > 0) {
        $excessFiat = round($invoiceAmount * ($excessCrypto / $expectedCrypto), 2);
        if ($excessFiat >= 0.01) {
            $amountPaid = round($invoiceAmount + $excessFiat, 2);
        }
    }

    addInvoicePayment($invoiceId, $whmcsTransId, $amountPaid, $paymentFee, $gatewayModuleName);

    logTransaction($gatewayModuleName, array('invoice_id' => $invoiceId, 'trans_id' => $whmcsTransId, 'amount' => $amountPaid, 'fee' => $paymentFee, 'excess_fiat' => $excessFiat), 'Invoice Payment Added Successfully');

    // Fetch invoice for notes
    $invoiceData = localAPI('GetInvoice', array('invoiceid' => $invoiceId), $adminUser);
    $existingNotes = is_array($invoiceData) && isset($invoiceData['notes']) ? (string) $invoiceData['notes'] : '';

    $utcTime = gmdate('Y-m-d H:i:s');
    $feePayerStr = (isset($gatewayParams['fee_paid_by_payer']) && (int) $gatewayParams['fee_paid_by_payer'] === 1) ? 'Payer' : 'Merchant';
    
    $diffCrypto = $cryptoPaid - ($expectedCrypto > 0 ? $expectedCrypto : $cryptoPaid);
    $diffFiat = $amountPaid - $invoiceAmount;

    if ($excessCrypto > 0 || $diffFiat > 0.009) {
        $diffStr = sprintf('Overpaid by %s %s (%s %s)', number_format(abs($diffCrypto), 8, '.', ''), strtoupper($coin), number_format(abs($diffFiat), 2, '.', ''), $currency);
    } elseif ($diffCrypto < -0.009 && $expectedCrypto > 0) {
        $diffStr = sprintf('Underpaid by %s %s (%s %s)', number_format(abs($diffCrypto), 8, '.', ''), strtoupper($coin), number_format(abs($diffFiat), 2, '.', ''), $currency);
    } else {
        $diffStr = 'Exact match (' . number_format($invoiceAmount, 2, '.', '') . ' ' . $currency . ')';
    }

    $creditAppliedStr = ($excessFiat >= 0.01) ? number_format($excessFiat, 2, '.', '') . ' ' . $currency : 'None';

    $paymentNote = sprintf(
        "[Vanryx Payment Confirmed - %s UTC]\n" .
        "Vanryx Invoice ID: %s\n" .
        "Cryptocurrency / Network: %s%s\n" .
        "Blockchain Tx Hash: %s\n" .
        "Expected Amount: %s %s / %s %s\n" .
        "Paid Amount: %s %s / %s %s\n" .
        "Difference: %s\n" .
        "Processing Fee: %s %s (Paid by %s)\n" .
        "Credit Applied: %s",
        $utcTime,
        ($trackId !== '' ? $trackId : $invoiceId),
        strtoupper($coin),
        (strcasecmp($network, $coin) !== 0 && trim($network) !== '' ? ' (' . strtoupper($network) . ')' : ''),
        ($txId !== '' ? $txId : 'N/A'),
        number_format($expectedCrypto > 0 ? $expectedCrypto : $cryptoPaid, 8, '.', ''),
        strtoupper($coin),
        number_format($invoiceAmount, 2, '.', ''),
        $currency,
        number_format($cryptoPaid > 0 ? $cryptoPaid : $amountPaid, 8, '.', ''),
        strtoupper($coin),
        number_format($amountPaid, 2, '.', ''),
        $currency,
        $diffStr,
        number_format($paymentFee, 2, '.', ''),
        $currency,
        $feePayerStr,
        $creditAppliedStr
    );

    if (strpos($existingNotes, $whmcsTransId) === false && strpos($existingNotes, $txId) === false) {
        $updatedNotes = $existingNotes !== '' ? $existingNotes . "\n\n" . $paymentNote : $paymentNote;
        localAPI('UpdateInvoice', array('invoiceid' => $invoiceId, 'notes' => $updatedNotes), $adminUser);
    }

    if ($excessCrypto > 0) {
        logActivity(sprintf('Vanryx Overpayment on Invoice #%d: +%s %s (~%s %s)', $invoiceId, $excessCrypto, strtoupper($coin), number_format($excessFiat, 2, '.', ''), $currency));
        logTransaction($gatewayModuleName, array('invoice_id' => $invoiceId, 'tx_id' => $txId, 'excess_crypto' => $excessCrypto, 'excess_fiat' => $excessFiat), 'Invoice Overpayment Recorded');
    }
} elseif ($event === 'transaction.pending') {
    logTransaction($gatewayModuleName, array('invoice_id' => $invoiceId, 'event' => $event), 'Webhook Processed: Payment Pending');
} elseif ($event === 'transaction.expired' || $event === 'Expired') {
    logTransaction($gatewayModuleName, array('invoice_id' => $invoiceId, 'event' => $event), 'Webhook Processed: Payment Expired');
} else {
    logTransaction($gatewayModuleName, array('invoice_id' => $invoiceId, 'event' => $event, 'invoice_status' => $invoiceStatus), 'Webhook Processed: ' . $event);
}

http_response_code(200);
header('Content-Type: application/json');
echo json_encode(array('status' => 'success'));
exit;
