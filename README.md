# Vanryx Crypto Payment Gateway for WHMCS

Accept cryptocurrency and digital asset payments seamlessly in your WHMCS billing system with Vanryx. Designed for fast setup, automated invoice reconciliation, and secure webhook verification.

## Features

- **Low Fees & Free Transfers**: Starting at `0.5%` transaction fees with `0%` internal transfers.
- **No-KYC Onboarding**: Fast, frictionless setup at [app.vanryx.com](https://app.vanryx.com) to start accepting payments immediately.
- **Multi-Asset Support**: Accept major cryptocurrencies and stablecoins with automatic conversion from your WHMCS invoice currency.
- **Hosted Checkout Invoices**: Redirects clients to a clean, hosted Vanryx payment page with configurable invoice expiration.
- **HMAC-SHA256 Webhook Security**: Authenticates every incoming callback using your Webhook HMAC Secret (`X-Vanryx-Signature`).
- **Automated Reconciliation & Overpayment Handling**: Marks invoices paid automatically, records Vanryx Invoice IDs and fees in WHMCS Transactions, logs full blockchain details in Invoice Notes, and credits overpayments to the client balance.

---

## Requirements

- **WHMCS**: 8.0 or higher (tested on WHMCS 8.13)
- **PHP**: 8.1 or 8.2+
- **PHP Extensions**: `curl`, `json`, `hash`
- **SSL / HTTPS**: Publicly accessible HTTPS `System URL` in WHMCS to receive webhook callbacks

---

## Installation

1. Download the latest release package directly:
   [vanryx-whmcs.zip](https://github.com/Vanryx/vanryx-whmcs/releases/download/v1.0.0/vanryx-whmcs.zip)
2. Extract the archive on your computer.
3. Upload the `modules` directory into your WHMCS root installation folder so the files are placed at:
   - `modules/gateways/vanryx.php`
   - `modules/gateways/callback/vanryx.php`
   - `modules/gateways/vanryx/logo.png`
   - `modules/gateways/vanryx/whmcs.json`
4. Log in to your WHMCS Admin Area.
5. Navigate to **System Settings > Payment Gateways > All Payment Gateways** and click **Vanryx Crypto Payments** to activate it.

---

## Configuration

1. Log in to [app.vanryx.com](https://app.vanryx.com), open your merchant settings, and copy your **API Key**.
2. Enable HMAC webhook signing in your Vanryx merchant settings and copy your **Webhook HMAC Secret**.
3. In WHMCS, navigate to **System Settings > Payment Gateways > Vanryx Crypto Payments**.
4. Configure your core gateway settings:
   - **Show on Order Form**: Checked
   - **Display Name**: `Vanryx Crypto Payments` (or your preferred checkout label)
   - **API Key**: Paste your Vanryx Merchant API Key
   - **Webhook HMAC Secret**: Paste your Vanryx Webhook HMAC Secret
5. Configure invoice and fee handling settings:
   - **Invoice Lifetime (Minutes)**: Payment window before expiration (default `60`)
   - **Fee Paid By Payer**: Choose whether the payer or merchant covers the processing fee
   - **Under-Paid Coverage (%)**: Optional tolerance percentage for minor underpayments (default `0`)
6. Click **Save Changes**.

---

## Webhook Events & Invoice Status Mapping

Vanryx communicates with your WHMCS installation securely via `POST` webhook callbacks sent to `[https://your-whmcs-domain.com/modules/gateways/callback/vanryx.php](https://your-whmcs-domain.com/modules/gateways/callback/vanryx.php)`. The module maps webhook events to WHMCS invoices and notes as follows:

| Event / Status | Action & WHMCS Invoice Handling |
| :--- | :--- |
| `transaction.pending` | Logs the pending transaction in **Billing > Gateway Log** while awaiting blockchain confirmations. |
| `transaction.confirmed` / `Confirmed` | **Fully Paid:** Verifies the `HMAC-SHA256` signature, records the Vanryx Invoice ID, coin/network, and fee in **Billing > Transactions**, adds a full payment breakdown (including the blockchain transaction hash) to **Invoice > Notes**, and marks the invoice **Paid**. <br>**Partial Payment:** Logs the partial payment details without marking the invoice paid. |
| `Overpaid` | Detects excess funds, records the overpayment difference in **Invoice > Notes**, marks the invoice **Paid**, and applies the excess fiat amount to the client's WHMCS credit balance. |
| `transaction.expired` / `Expired` | Logs the expiration event in **Billing > Gateway Log** without altering unpaid invoice status. |

---

## Troubleshooting & FAQ

### Payment method does not appear on the invoice or checkout page
- Ensure **Show on Order Form** is checked in **System Settings > Payment Gateways > Vanryx Crypto Payments**.
- Verify that your WHMCS installation meets the minimum PHP 8.1+ and WHMCS 8.x requirements.

### Webhook verification failing or invoices not updating
- Confirm that **Webhook HMAC Secret** in WHMCS matches the signing secret in your Vanryx merchant settings.
- Verify that your WHMCS **System URL** uses `https://` and is publicly reachable (not blocked by firewall rules or maintenance mode).
- Review incoming requests and signature validation diagnostics under **Billing > Gateway Log** in your WHMCS Admin Area.

---

## Support

- **Website**: [vanryx.com](https://vanryx.com)
- **Merchant Dashboard**: [app.vanryx.com](https://app.vanryx.com)
- **Documentation**: [docs.vanryx.com](https://docs.vanryx.com)

---

## License

This module is open-source software licensed under the [MIT License](LICENSE).
