# SACASAI WhatsApp Integration (`sacasai-whatsapp-api` — PHP)

Production-ready **PHP 8+** backend (zero Composer dependencies) for integrating Meta WhatsApp Cloud API with **sacasai.in** on Hostinger.

## Project Structure

```text
sacasai-whatsapp-api/
  index.php
  .htaccess
  .env.example
  .gitignore
  README.md
  config/
    env.php
  controllers/
    WhatsAppController.php
  services/
    WhatsAppService.php
```

## Prerequisites

- **PHP 8.1+** (tested on **PHP 8.4.22**) with `curl`, `json`, and `hash` extensions enabled (enabled by default on Hostinger).
- **Meta Developer App** with the **WhatsApp** product added (keep in Development mode until ready to go live).

## Environment Variables

Copy `.env.example` to `.env` and fill in your values (never commit `.env` to Git):

| Variable | Description |
| --- | --- |
| `APP_ENV` | `development` or `production` |
| `WHATSAPP_ACCESS_TOKEN` | Meta System User / Temporary WhatsApp Access Token |
| `WHATSAPP_PHONE_NUMBER_ID` | Phone Number ID from Meta WhatsApp API Setup |
| `WHATSAPP_VERIFY_TOKEN` | Custom secret string you configure in Meta Webhook settings |
| `META_APP_SECRET` | App Secret from Meta App Settings -> Basic (used to verify `X-Hub-Signature-256`) |
| `GRAPH_API_VERSION` | Meta Graph API version (e.g. `v22.0`) |

## Local Development

1. **Create `.env`:**
   ```powershell
   cd sacasai-whatsapp-api
   Copy-Item .env.example .env
   ```
   Edit `.env` with your credentials.

2. **Start the built-in PHP development server:**
   ```powershell
   php -S 127.0.0.1:8000 index.php
   ```

3. **Verify locally:**
   - Health check: `GET http://127.0.0.1:8000/health`
   - Webhook verification: `GET http://127.0.0.1:8000/webhook/whatsapp?hub.mode=subscribe&hub.verify_token=YOUR_TOKEN&hub.challenge=12345`

## API Endpoints

- `GET /health` — Returns service health, PHP runtime version, and timestamp.
- `GET /webhook/whatsapp` — Meta Webhook verification challenge endpoint.
- `POST /webhook/whatsapp` — Receives incoming WhatsApp messages and delivery status updates. Validates `X-Hub-Signature-256` against the raw request body.
- `POST /api/whatsapp/send-message` — Sends a WhatsApp text or template message via Meta Graph API.
  - Text example body:
    ```json
    {
      "to": "919876543210",
      "type": "text",
      "text": "Your SACASAI order #1042 has been shipped!"
    }
    ```
  - Template example body:
    ```json
    {
      "to": "919876543210",
      "type": "template",
      "templateName": "order_confirmation",
      "languageCode": "en_US",
      "components": []
    }
    ```

## Hostinger Deployment (Shared Hosting / hPanel for `sacasai.in`)

1. **Select PHP 8.2 or 8.3/8.4** in Hostinger **hPanel → Advanced → PHP Configuration**.
2. **Upload files:**
   - Recommended: Create a subdomain such as `api.sacasai.in` (or `whatsapp.sacasai.in`) with **SSL (HTTPS)** enabled.
   - Upload the contents of `sacasai-whatsapp-api/` into the subdomain's `public_html` folder (or into `public_html/whatsapp-api/` on `sacasai.in`).
   - Ensure `.htaccess` is uploaded (enable "Show hidden files" in Hostinger File Manager).
3. **Create `.env` on the server:**
   - Copy `.env.example` to `.env` in the same folder as `index.php`, set `APP_ENV=production`, and fill in your Meta credentials.
   - `.htaccess` automatically blocks public HTTP access to `.env`, `.gitignore`, `README.md`, `config/`, `controllers/`, and `services/`.
4. **Connect Meta Webhook:**
   - Open **Meta for Developers → Your App → WhatsApp → Configuration → Webhook**.
   - Set **Callback URL** to `https://api.sacasai.in/webhook/whatsapp` (or `https://sacasai.in/whatsapp-api/webhook/whatsapp`).
   - Set **Verify Token** to match `WHATSAPP_VERIFY_TOKEN`.
   - Click **Verify and Save**, then subscribe to `messages`.
