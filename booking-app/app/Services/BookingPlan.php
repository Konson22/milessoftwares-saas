<?php

namespace App\Services;

use App\Models\Resource;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * What a request asks for: one period and the resources (with units) it
 * takes. Resources come loaded with their type and opening hours.
 */
final class BookingPlan
{
    /**
     * @param  array<int, int>  $lines  resource id => quantity, in the order asked
     * @param  Collection<int, \App\Models\Resource>  $resources  keyed by id
     */
    public function __construct(
        public readonly CarbonImmutable $startsAt,
        public readonly CarbonImmutable $endsAt,
        public readonly array $lines,
        public readonly Collection $resources,
        public readonly ?int $participants = null,
    ) {}

    /**
     * @param  array<int, int>  $lines
     */
    public static function load(CarbonImmutable $startsAt, CarbonImmutable $endsAt, array $lines, ?int $participants = null): self
    {
        $resources = Resource::query()->with('type', 'schedules')->whereKey(array_keys($lines))->get()->keyBy('id');

        return new self($startsAt, $endsAt, $lines, $resources, $participants);
    }

    public function at(CarbonImmutable $startsAt, CarbonImmutable $endsAt): self
    {
        return new self($startsAt, $endsAt, $this->lines, $this->resources, $this->participants);
    }

    /** The same request with the first resource swapped for another. */
    public function replacingFirst(Resource $resource): self
    {
        $lines = $this->lines;
        $first = (int) array_key_first($lines);
        $quantity = $lines[$first];
        unset($lines[$first]);

        return new self($this->startsAt, $this->endsAt, [$resource->id => $quantity] + $lines,
            $this->resources->except([$first])->put($resource->id, $resource), $this->participants);
    }

    public function first(): Resource
    {
        return $this->resource((int) array_key_first($this->lines));
    }

    public function resource(int $id): Resource
    {
        $resource = $this->resources->get($id);
        if (! $resource instanceof Resource) {
            throw new \LogicException("Resource {$id} is not part of this plan.");
        }

        return $resource;
    }

    public function minutes(): int
    {
        return (int) $this->startsAt->diffInMinutes($this->endsAt);
    }
}
