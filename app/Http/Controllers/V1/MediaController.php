<?php

namespace Crater\Http\Controllers\V1;

use Crater\Http\Controllers\Controller;
use Crater\Models\Company;
use Crater\Models\Customer;
use Crater\Models\Estimate;
use Crater\Models\Invoice;
use Crater\Models\Payment;
use Crater\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * GET /storage/{path}: serves the media disk (no public/storage symlink on Vercel).
 *
 * Access rules (audit F6 / P1-4):
 *  - never backups/probe files, never path tricks;
 *  - public: the company `logo` collection only (login page, customer portal, e-mails);
 *  - valid temporary signed URL (what AppUrlGenerator hands out for everything else);
 *  - or an authenticated user (web session or bearer token) belonging to the media's company;
 *  - or an authenticated portal customer for their own avatar / documents.
 * Anything else answers 404 (do not reveal whether the object exists).
 */
class MediaController extends Controller
{
    public const PUBLIC_COLLECTIONS = ['logo'];

    public function __invoke(Request $request, string $path)
    {
        abort_if(
            preg_match('#(^|/)\.\.?(/|$)#', $path) || preg_match('#^(backups|__crater_check|__disk-check)/#', $path),
            404
        );

        $disk = Storage::disk(config('media-library.disk_name'));
        abort_unless($this->allowed($request, $path), 404);
        abort_unless($disk->exists($path), 404);

        return $disk->response($path, null, [
            'Cache-Control' => $this->isPublic($path) ? 'public, max-age=86400' : 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function allowed(Request $request, string $path): bool
    {
        if ($this->isPublic($path)) {
            return true;
        }
        if ($request->hasValidSignature()) {
            return true;
        }

        $user = Auth::guard('web')->user() ?: Auth::guard('sanctum')->user();
        $customer = Auth::guard('customer')->user();
        if (! $user && ! $customer) {
            return false;
        }

        foreach ($this->mediaFor($path) as $media) {
            $model = $this->safeModel($media);
            if (! $model) {
                continue;
            }
            if ($user instanceof User && $this->userOwns($user, $model)) {
                return true;
            }
            if ($customer instanceof Customer && $this->customerOwns($customer, $model)) {
                return true;
            }
        }

        return false;
    }

    private function isPublic(string $path): bool
    {
        foreach ($this->mediaFor($path) as $media) {
            if (in_array($media->collection_name, self::PUBLIC_COLLECTIONS, true)) {
                return true;
            }
        }

        $loginLogo = function_exists('get_app_setting') ? get_app_setting('login_page_logo') : null;

        return $loginLogo && ltrim((string) $loginLogo, '/') === ltrim($path, '/');
    }

    /** Media rows the path can belong to: `{id}/file...` or the shared Invoices|Estimates|Payments/<name> folders. */
    private function mediaFor(string $path)
    {
        $segments = explode('/', ltrim($path, '/'));
        $first = $segments[0] ?? '';

        if (ctype_digit($first)) {
            return Media::query()->whereKey((int) $first)->get();
        }
        if (in_array($first, ['Invoices', 'Estimates', 'Payments'], true) && count($segments) >= 2) {
            return Media::query()
                ->whereIn('model_type', [Invoice::class, Estimate::class, Payment::class])
                ->where('file_name', end($segments))
                ->get();
        }

        return collect();
    }

    private function safeModel(Media $media)
    {
        try {
            return $media->model;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function userOwns(User $user, $model): bool
    {
        if ($model instanceof User) {
            return $model->id === $user->id || $this->sharesCompany($user, $model);
        }
        $companyId = $model instanceof Company ? $model->id : ($model->company_id ?? null);

        return $companyId !== null && $user->hasCompany($companyId);
    }

    private function sharesCompany(User $user, User $other): bool
    {
        $ids = fn (User $u) => \DB::table('user_company')->where('user_id', $u->id)->pluck('company_id');

        return $ids($other)->intersect($ids($user))->isNotEmpty();
    }

    private function customerOwns(Customer $customer, $model): bool
    {
        if ($model instanceof Customer) {
            return $model->id === $customer->id;
        }

        return isset($model->customer_id) && (int) $model->customer_id === (int) $customer->id;
    }
}
