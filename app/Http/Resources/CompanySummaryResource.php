<?php

namespace Crater\Http\Resources;

use Crater\Support\RequestMemo;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Company payload for nesting inside other resources. Omits roles/abilities,
 * which are large and cost several queries per row.
 */
class CompanySummaryResource extends JsonResource
{
    public function toArray($request)
    {
        // Every row of a list nests the same company; build its payload once per request.
        return RequestMemo::remember('company_summary.'.$this->id, function () {
            return [
                'id' => $this->id,
                'name' => $this->name,
                'logo' => $this->logo,
                'logo_path' => $this->logo_path,
                'unique_hash' => $this->unique_hash,
                'owner_id' => $this->owner_id,
                'slug' => $this->slug,
                'address' => $this->when($this->address, function () {
                    return new AddressResource($this->address);
                }),
            ];
        });
    }
}
