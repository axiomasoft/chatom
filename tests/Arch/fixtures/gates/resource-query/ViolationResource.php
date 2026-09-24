<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Fixtures\Gates\ResourceQuery;

use Illuminate\Http\Resources\Json\JsonResource;

final class ViolationResource extends JsonResource
{
    public function toArray($request): array
    {
        $this->resource->save();

        return [];
    }
}
