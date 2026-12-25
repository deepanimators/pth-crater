<?php

namespace Modules\PaymentLinks\Http;

use Crater\Http\Controllers\Controller;
use Crater\Support\Modules\ModuleGate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\PaymentLinks\Gateways\PaymentGateway;
use Modules\PaymentLinks\Services\CredentialStore;
use Modules\PaymentLinks\Services\WebhookProcessor;

/**
 * Public, unauthenticated entry points. Neither trusts a `company` header: the company is always the one that
 * owns the link (pay page) or the webhook key (webhook), and the webhook body must carry a valid HMAC of that
 * company's own webhook secret.
 */
class PublicPaymentController extends Controller
{
    /** GET /api/v1/pay/{token}  (middleware `signed`) */
    public function pay(Request $request, string $token)
    {
        $link = DB::table('payment_links')->where('token', $token)->first();
        $invoice = $link ? DB::table('invoices')->where('company_id', $link->company_id)->where('id', $link->invoice_id)->first() : null;

        if (! $link || ! $invoice || ! ModuleGate::allows('payment-links', (int) $link->company_id)) {
            abort(404);
        }

        $company = DB::table('companies')->where('id', $link->company_id)->value('name');
        $open = in_array($link->status, ['created', 'partially_paid'], true)
            && (! $link->expires_at || strtotime((string) $link->expires_at) > time())
            && strpos((string) $link->short_url, 'https://') === 0;
        $remaining = max(0, (int) $link->amount - (int) $link->amount_paid);
        $fmt = function ($minor) {
            return number_format($minor / 100, 2);
        };

        $e = function ($v) {
            return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        };
        $button = $open
            ? '<a class="btn" href="'.$e($link->short_url).'" rel="noopener">Pay '.$e($link->currency).' '.$e($fmt($remaining)).'</a>'
            : '<p class="muted">This payment link is '.$e(str_replace('_', ' ', $link->status)).($link->status === 'created' ? ' or has expired' : '').'.</p>';

        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            .'<meta name="robots" content="noindex"><title>Pay invoice '.$e($invoice->invoice_number).'</title>'
            .'<style>body{font-family:system-ui,sans-serif;background:#f5f6f8;margin:0;padding:24px;color:#1a1d23}main{max-width:420px;margin:8vh auto;background:#fff;border-radius:12px;padding:28px;box-shadow:0 1px 4px #0002}'
            .'.btn{display:block;text-align:center;background:#2457f5;color:#fff;border-radius:8px;padding:14px;text-decoration:none;font-weight:600;margin-top:20px}.muted{color:#667}</style></head><body><main>'
            .'<p class="muted">'.$e($company).'</p><h1>Invoice '.$e($invoice->invoice_number).'</h1>'
            .'<p>Amount due: <strong>'.$e($link->currency).' '.$e($fmt($remaining)).'</strong></p>'.$button.'</main></body></html>';

        return response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    /** POST /api/v1/webhooks/payment-links/{key} */
    public function webhook(Request $request, string $key, CredentialStore $credentials, PaymentGateway $gateway, WebhookProcessor $processor)
    {
        $resolved = $credentials->forWebhookKey($key);

        if (! $resolved || ! ModuleGate::allows('payment-links', $resolved['company_id'], true)) {
            return response()->json(['status' => 'unknown'], 404);
        }

        $raw = $request->getContent();
        if (! $gateway->verifySignature($raw, $request->header('X-Razorpay-Signature'), $resolved['credentials']['webhook_secret'])) {
            return response()->json(['status' => 'bad_signature'], 401);
        }

        $event = json_decode($raw, true);
        if (! is_array($event)) {
            return response()->json(['status' => 'bad_payload'], 400);
        }

        $eventId = (string) ($request->header('X-Razorpay-Event-Id') ?: hash('sha256', $raw));

        try {
            $status = $processor->handle($resolved['company_id'], $eventId, $event);
        } catch (\Throwable $e) {
            \Log::channel('stderr')->error('payment link webhook failed', ['company_id' => $resolved['company_id'], 'error' => $e->getMessage()]);

            return response()->json(['status' => 'error'], 500);   // the provider retries; the inbox makes that safe
        }

        return response()->json(['status' => $status]);
    }
}
