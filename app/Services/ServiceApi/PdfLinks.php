<?php

namespace Crater\Services\ServiceApi;

use Barryvdh\DomPDF\Facade as PDF;
use Crater\Models\Company;
use Crater\Models\CompanySetting;
use Crater\Models\Invoice;
use Crater\Models\SalesNote;
use Illuminate\Support\Facades\App;

/**
 * Public, short-lived, single-document PDF links: HMAC-SHA256 over "v1|company|kind|id|expires" with a secret that is
 * separate from the API keys (SERVICE_API_SIGNING_SECRET; rotate it to revoke every outstanding link).
 * The PDF is rendered on request (never stale); company logos are JPEG-only in this runtime (Company::getPdfLogo).
 */
class PdfLinks
{
    public const KINDS = ['invoice', 'credit-note'];

    public static function issue(string $kind, int $id, int $companyId, int $ttl): array
    {
        $ttl = max(1, min($ttl, (int) config('service_api.pdf_link.max_ttl')));
        $expires = time() + $ttl;

        $url = url('/api/v1/service/pdf/'.$kind.'/'.$id).'?'.http_build_query([
            'expires' => $expires,
            'sig' => self::signature(self::secrets()[0], $companyId, $kind, $id, $expires),
        ]);

        return ['url' => $url, 'expires_at' => gmdate('c', $expires)];
    }

    /** @return string 'ok' | 'invalid' | 'expired' */
    public static function verify(string $kind, int $id, int $companyId, $expires, $sig): string
    {
        if (! in_array($kind, self::KINDS, true) || ! ctype_digit((string) $expires) || ! is_string($sig) || $sig === '') {
            return 'invalid';
        }

        $expires = (int) $expires;
        $valid = false;
        foreach (self::secrets() as $secret) {
            // every candidate is evaluated so timing never says which secret matched
            $valid = hash_equals(self::signature($secret, $companyId, $kind, $id, $expires), $sig) || $valid;
        }

        if (! $valid) {
            return 'invalid';
        }

        // a link can never outlive the configured maximum, even if one was signed with a longer expiry
        if ($expires > time() + (int) config('service_api.pdf_link.max_ttl') + 60) {
            return 'invalid';
        }

        return $expires < time() ? 'expired' : 'ok';
    }

    /** @return array{0:string,1:string} [binary pdf, file name] */
    public static function render(string $kind, int $id): array
    {
        if ($kind === 'invoice') {
            $invoice = Invoice::findOrFail($id);
            $invoice->load('items.taxes', 'taxes', 'customer', 'company');

            return [$invoice->getPDFData()->output(), self::fileName($invoice->invoice_number)];
        }

        $note = SalesNote::with('customer.billingAddress', 'items.taxes', 'taxes', 'currency', 'invoice:id,invoice_number,invoice_date')->findOrFail($id);
        $company = Company::with('address')->findOrFail($note->company_id);

        App::setLocale(CompanySetting::getSetting('language', $note->company_id) ?: 'en');

        $pdf = PDF::loadView('app.pdf.accounting.sales-note', [
            'note' => $note,
            'company' => $company,
            'currency' => optional($note->currency)->code ?: optional($note->currency)->symbol,
            'noteTaxes' => $note->taxes->groupBy(function ($t) {
                return $t->name.'|'.$t->percent;
            }),
            'dateFormat' => CompanySetting::getSetting('carbon_date_format', $note->company_id) ?: 'd M Y',
        ]);

        return [$pdf->output(), self::fileName($note->note_number)];
    }

    protected static function fileName(string $number): string
    {
        return preg_replace('/[^A-Za-z0-9._-]+/', '-', $number).'.pdf';
    }

    protected static function signature(string $secret, int $companyId, string $kind, int $id, int $expires): string
    {
        return rtrim(strtr(base64_encode(hash_hmac('sha256', implode('|', ['v1', $companyId, $kind, $id, $expires]), $secret, true)), '+/', '-_'), '=');
    }

    /** @return string[] signing secret first, then the optional previous one (overlap while rotating) */
    protected static function secrets(): array
    {
        // no dedicated secret configured: derive one from the application key (set SERVICE_API_SIGNING_SECRET to be able to rotate it)
        $current = config('service_api.pdf_link.secret') ?: 'app-key:'.config('app.key');
        $list = [self::derive($current)];

        if (config('service_api.pdf_link.previous_secret')) {
            $list[] = self::derive(config('service_api.pdf_link.previous_secret'));
        }

        return $list;
    }

    protected static function derive(string $secret): string
    {
        return hash_hmac('sha256', 'tucbook-service-pdf-link-v1', $secret);
    }
}
