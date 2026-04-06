<?php

namespace App\Models\Traits;

trait HasHierarchy
{
    /**
     * Get all descendant IDs of this model (including this model's ID).
     */
    public function getDescendantIds(): array
    {
        $ids = [$this->id];

        foreach ($this->children as $child) {
            $ids = array_merge($ids, $child->getDescendantIds());
        }

        return $ids;
    }

    /**
     * Get all descendant IDs for multiple models.
     *
     * @param array $ids Array of model IDs
     * @return array Array of all IDs including descendants
     */
    public static function expandWithDescendants(array $ids): array
    {
        $allIds = [];

        $models = static::whereIn('id', $ids)->get();

        foreach ($models as $model) {
            $allIds = array_merge($allIds, $model->getDescendantIds());
        }

        return array_unique($allIds);
    }
}
