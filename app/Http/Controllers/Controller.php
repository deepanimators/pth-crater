<?php

namespace Crater\Http\Controllers;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Foundation\Bus\DispatchesJobs;
use Illuminate\Foundation\Validation\ValidatesRequests;
use Illuminate\Routing\Controller as BaseController;

class Controller extends BaseController
{
    use AuthorizesRequests;
    use DispatchesJobs;
    use ValidatesRequests;

    /**
     * Report endpoints live in the web group and are opened as plain GETs (PDF), so a normal
     * validate() would redirect; always answer 422 JSON when from_date/to_date are missing or malformed.
     */
    protected function validateReportDates(\Illuminate\Http\Request $request): void
    {
        $validator = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'from_date' => ['required', 'date_format:Y-m-d'],
            'to_date' => ['required', 'date_format:Y-m-d'],
        ]);

        if ($validator->fails()) {
            throw new \Illuminate\Http\Exceptions\HttpResponseException(
                response()->json(['message' => 'The given data was invalid.', 'errors' => $validator->errors()], 422)
            );
        }
    }
}
