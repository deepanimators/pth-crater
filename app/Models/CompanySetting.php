<?php

namespace Crater\Models;

use Crater\Support\RequestMemo;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CompanySetting extends Model
{
    use HasFactory;

    protected $fillable = ['company_id', 'option', 'value'];

    protected static function booted()
    {
        $forget = function ($setting) {
            RequestMemo::forget(self::memoKey($setting->company_id, $setting->option));
        };

        static::saved($forget);
        static::deleted($forget);
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function scopeWhereCompany($query, $company_id)
    {
        $query->where('company_id', $company_id);
    }

    public static function setSettings($settings, $company_id)
    {
        foreach ($settings as $key => $value) {
            RequestMemo::forget(self::memoKey($company_id, $key));

            self::updateOrCreate(
                [
                    'option' => $key,
                    'company_id' => $company_id,
                ],
                [
                    'option' => $key,
                    'company_id' => $company_id,
                    'value' => $value ?? '', // company_settings.value is NOT NULL; ConvertEmptyStringsToNull turns "" into null
                ]
            );
        }
    }

    public static function getAllSettings($company_id)
    {
        return static::whereCompany($company_id)->get()->mapWithKeys(function ($item) use ($company_id) {
            RequestMemo::put(self::memoKey($company_id, $item['option']), $item['value']);

            return [$item['option'] => $item['value']];
        });
    }

    public static function getSettings($settings, $company_id)
    {
        return static::whereIn('option', $settings)->whereCompany($company_id)
            ->get()->mapWithKeys(function ($item) {
                return [$item['option'] => $item['value']];
            });
    }

    protected static function memoKey($company_id, $key): string
    {
        return 'company_setting.'.$company_id.'.'.$key;
    }

    public static function getSetting($key, $company_id)
    {
        return RequestMemo::remember(self::memoKey($company_id, $key), function () use ($key, $company_id) {
            $setting = static::whereOption($key)->whereCompany($company_id)->first();

            return $setting ? $setting->value : null;
        });
    }
}
