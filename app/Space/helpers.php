<?php

use Crater\Models\CompanySetting;
use Crater\Models\Currency;
use Crater\Models\CustomField;
use Crater\Models\Setting;
use Illuminate\Support\Str;

/**
 * Get company setting
 *
 * @param $company_id
 * @return string
 */
function get_company_setting($key, $company_id)
{
    if (\Storage::disk('local')->has('database_created')) {
        return CompanySetting::getSetting($key, $company_id);
    }
}

/**
 * Get app setting
 *
 * @param $company_id
 * @return string
 */
function get_app_setting($key)
{
    if (\Storage::disk('local')->has('database_created')) {
        return Setting::getSetting($key);
    }
}

/**
 * Get page title
 *
 * @param $company_id
 * @return string
 */
function get_page_title($company_id)
{
    $routeName = Route::currentRouteName();

    $pageTitle = null;
    $defaultPageTitle = 'TUC Book - Invoicing Platform';

    if (\Storage::disk('local')->has('database_created')) {
        if ($routeName === 'customer.dashboard') {
            $pageTitle = CompanySetting::getSetting('customer_portal_page_title', $company_id);

            return $pageTitle ? $pageTitle : $defaultPageTitle;
        }

        $pageTitle = Setting::getSetting('admin_page_title');

        return $pageTitle ? $pageTitle : $defaultPageTitle;
    }

    // not installed yet: never return null into the <title> tag
    return $defaultPageTitle;
}

/**
 * Set Active Path
 *
 * @param $path
 * @param string $active
 * @return string
 */
function set_active($path, $active = 'active')
{
    return call_user_func_array('Request::is', (array)$path) ? $active : '';
}

/**
 * @param $path
 * @return mixed
 */
function is_url($path)
{
    return call_user_func_array('Request::is', (array)$path);
}

/**
 * @param string $type
 * @return string
 */
function getCustomFieldValueKey(string $type)
{
    switch ($type) {
        case 'Input':
            return 'string_answer';

        case 'TextArea':
            return 'string_answer';

        case 'Phone':
            return 'number_answer';

        case 'Url':
            return 'string_answer';

        case 'Number':
            return 'number_answer';

        case 'Dropdown':
            return 'string_answer';

        case 'Switch':
            return 'boolean_answer';

        case 'Date':
            return 'date_answer';

        case 'Time':
            return 'time_answer';

        case 'DateTime':
            return 'date_time_answer';

        default:
            return 'string_answer';
    }
}

/**
 * @param $money
 * @return formated_money
 */
function format_money_pdf($money, $currency = null)
{
    $money = $money / 100;

    if (! $currency) {
        $currency = Currency::findOrFail(CompanySetting::getSetting('currency', 1));
    }

    $format_money = number_format(
        $money,
        $currency->precision,
        $currency->decimal_separator,
        $currency->thousand_separator
    );

    $currency_with_symbol = '';
    if ($currency->swap_currency_symbol) {
        $currency_with_symbol = $format_money.'<span style="font-family: DejaVu Sans;">'.$currency->symbol.'</span>';
    } else {
        $currency_with_symbol = '<span style="font-family: DejaVu Sans;">'.$currency->symbol.'</span>'.$format_money;
    }

    return $currency_with_symbol;
}

/**
 * @param $string
 * @return string
 */
function clean_slug($model, $title, $id = 0)
{
    // Normalize the title
    $slug = Str::upper('CUSTOM_'.$model.'_'.Str::slug($title, '_'));

    // Get any that could possibly be related.
    // This cuts the queries down by doing it once.
    $allSlugs = getRelatedSlugs($model, $slug, $id);

    // If we haven't used it before then we are all good.
    if (! $allSlugs->contains('slug', $slug)) {
        return $slug;
    }

    // Just append numbers like a savage until we find not used.
    for ($i = 1; $i <= 10; $i++) {
        $newSlug = $slug.'_'.$i;
        if (! $allSlugs->contains('slug', $newSlug)) {
            return $newSlug;
        }
    }

    throw new \Exception('Can not create a unique slug');
}

function getRelatedSlugs($type, $slug, $id = 0)
{
    return CustomField::select('slug')->where('slug', 'like', $slug.'%')
        ->where('model_type', $type)
        ->where('id', '<>', $id)
        ->get();
}

function respondJson($error, $message)
{
    return response()->json([
        'error' => $error,
        'message' => $message
    ], 422);
}

/**
 * Case-insensitive LIKE operator for the current database driver
 * (Postgres LIKE is case-sensitive, MySQL's is not).
 */
function like_op()
{
    return \DB::connection()->getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';
}

/**
 * width/height attributes that fit a data-URI logo inside a box, keeping its
 * aspect ratio. dompdf ignores max-width/max-height, so the size is computed here
 * (getimagesizefromstring needs no GD).
 */
function pdf_logo_attrs($dataUri, $maxWidth = 220, $maxHeight = 60)
{
    $comma = strpos((string) $dataUri, ',');
    $info = $comma === false ? false : @getimagesizefromstring(base64_decode(substr($dataUri, $comma + 1)));

    if (! $info || $info[0] < 1 || $info[1] < 1) {
        return 'height="'.$maxHeight.'"';
    }

    $scale = min($maxWidth / $info[0], $maxHeight / $info[1]);

    return 'width="'.round($info[0] * $scale).'" height="'.round($info[1] * $scale).'"';
}

if (! function_exists('safe_upload_name')) {
    /**
     * Client-supplied upload name reduced to a harmless basename (no paths, no odd characters, bounded length).
     * When the base64 data URI is given, the extension is derived from the detected content (finfo), never from
     * the client supplied name ("logo.html" carrying PNG bytes is stored as "logo.png").
     */
    function safe_upload_name($name, $dataUri = null): string
    {
        $name = preg_replace('/[^A-Za-z0-9._-]+/', '_', basename(str_replace('\\', '/', (string) $name)));
        $name = ltrim((string) $name, '.');

        if ($dataUri !== null) {
            $comma = strpos((string) $dataUri, ',');
            $bytes = $comma === false ? false : base64_decode(substr((string) $dataUri, $comma + 1), true);
            $ext = $bytes === false ? false : @finfo_buffer(finfo_open(), $bytes, FILEINFO_EXTENSION);
            $ext = $ext && $ext !== '???' ? preg_replace('/[^a-z0-9].*$/', '', strtolower($ext)) : '';
            $stem = pathinfo($name, PATHINFO_FILENAME);
            $name = ($stem !== '' ? $stem : 'upload').($ext !== '' ? '.'.$ext : '');
        }

        return substr($name !== '' ? $name : 'upload', -100);
    }
}
