<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Models;

use craft\base\ElementInterface;
use craft\elements\Asset;
use PutYourLightsOn\Blitz\Behaviors\ElementChangedBehavior;
use PutYourLightsOn\Blitz\Helpers\ElementTypeHelper;

/**
 * Used for storing, manipulating and returning data during a refresh cache
 * request.
 *
 * @property-read int[] $cacheIds
 * @property-read array $elementTypes
 * @property-read int[] $assetsChangedByFile
 * @property-read int[] $assetsChangedByImage
 *
 * @since 4.4.0
 */
class RefreshDataModel extends BaseDataModel
{
    /**
     * @var array{
     *          cacheIds: array<int, int[]|bool>,
     *          elements: array<string, array{
     *              sourceIds: array<int, bool>,
     *              elementIds: array<int, bool>,
     *              siteIds?: array<int, array<int, bool>>,
     *              movedElementIds?: array<int, bool>,
     *              changedAttributes: array<int, array<string, bool>>,
     *              isChangedByAttributes: array<int, bool>,
     *              isChangedByAssetFile: array<int, bool>,
     *          }>,
     *      }
     */
    public array $data = [
        'cacheIds' => [],
        'elements' => [],
    ];

    public static function createFromData(array $data): self
    {
        return new self(['data' => $data]);
    }

    public static function createFromElement(ElementInterface $element): self
    {
        $refreshData = new self();
        $refreshData->addElement($element);

        return $refreshData;
    }

    /**
     * @return int[]
     */
    public function getCacheIds(): array
    {
        return $this->getKeysAsValues(['cacheIds']);
    }

    /**
     * @return array
     */
    public function getElementTypes(): array
    {
        return $this->getKeysAsValues(['elements']);
    }

    /**
     * @return int[]
     */
    public function getSourceIds(string $elementType): array
    {
        return $this->getKeysAsValues(['elements', $elementType, 'sourceIds']);
    }

    /**
     * @return int[]
     */
    public function getElementIds(string $elementType): array
    {
        return $this->getKeysAsValues(['elements', $elementType, 'elementIds']);
    }

    public function getIsMoved(string $elementType, int $elementId): bool
    {
        return $this->data['elements'][$elementType]['movedElementIds'][$elementId] ?? false;
    }

    /**
     * @return string[]
     */
    public function getChangedAttributes(string $elementType, int $elementId): array
    {
        return $this->getKeysAsValues(['elements', $elementType, 'changedAttributes', $elementId]);
    }

    /**
     * @return string[]
     */
    public function getCombinedChangedAttributes(string $elementType): array
    {
        return $this->getCombinedChanged($elementType, 'changedAttributes');
    }

    public function getIsChangedByAttributes(string $elementType, int $elementId): bool
    {
        return $this->data['elements'][$elementType]['isChangedByAttributes'][$elementId] ?? false;
    }

    public function getCombinedIsChangedByAttributes(string $elementType): bool
    {
        $elementIds = $this->getElementIds($elementType);

        return $elementIds !== [] && array_all(
            $elementIds,
            fn(int $elementId) => $this->getIsChangedByAttributes($elementType, $elementId),
        );
    }

    /**
     * @return int[]
     */
    public function getAssetsChangedByFile(): array
    {
        return $this->getKeysAsValues(['elements', Asset::class, 'isChangedByAssetFile']);
    }

    public function addCacheId(int $cacheId): void
    {
        $this->data['cacheIds'][$cacheId] = true;
    }

    public function addCacheIds(array $cacheIds): void
    {
        foreach ($cacheIds as $cacheId) {
            $this->addCacheId($cacheId);
        }
    }

    public function addSourceId(string $elementType, int $sourceId): void
    {
        $this->data['elements'][$elementType]['sourceIds'][$sourceId] = true;
    }

    public function addElementId(string $elementType, int $elementId, ?array $siteIds = null): void
    {
        $siteIds = $siteIds ?? [BaseDataModel::SITE_ID_ANY];
        $elementTypeData = &$this->data['elements'][$elementType];

        if (isset($elementTypeData['elementIds'][$elementId]) && !isset($elementTypeData['siteIds'][$elementId])) {
            $elementTypeData['siteIds'][$elementId][BaseDataModel::SITE_ID_ANY] = true;
        }

        $elementTypeData['elementIds'][$elementId] = true;

        foreach ($siteIds as $siteId) {
            $elementTypeData['siteIds'][$elementId][$siteId] = true;
        }
    }

    /**
     * Returns null when any site may be affected.
     *
     * @return int[]|null
     */
    public function getElementSiteIds(string $elementType, int $elementId): ?array
    {
        $sites = $this->data['elements'][$elementType]['siteIds'][$elementId] ?? self::SITE_IDS_ANY;

        if (isset($sites[BaseDataModel::SITE_ID_ANY])) {
            return null;
        }

        return array_keys($sites);
    }

    public function addElementIds(string $elementType, array $elementIds): void
    {
        foreach ($elementIds as $elementId) {
            $this->addElementId($elementType, $elementId);
        }
    }

    public function addElement(ElementInterface $element, ?ElementChangedBehavior $elementChanged = null): void
    {
        $this->addElementId($element::class, $element->id, $elementChanged?->getAffectedSiteIds());

        $sourceIdAttribute = ElementTypeHelper::getSourceIdAttribute($element::class);
        if ($sourceIdAttribute !== null) {
            $sourceId = $element->{$sourceIdAttribute} ?? null;
            if ($sourceId !== null) {
                $this->addSourceId($element::class, $sourceId);
            }
        }

        if ($elementChanged !== null) {
            $this->addChangedAttributes($element, $elementChanged->changedAttributes);
            $this->addIsChangedByAttributes($element, $elementChanged->isChangedByAttributes);
            $this->addIsChangedByAssetFile($element, $elementChanged->isChangedByAssetFile);
        }
    }

    public function addElements(array $elements): void
    {
        foreach ($elements as $element) {
            $this->addElement($element);
        }
    }

    public function addIsMoved(ElementInterface $element): void
    {
        $this->data['elements'][$element::class]['movedElementIds'][$element->id] = true;
        $this->addIsChangedByAttributes($element, false);
    }

    public function addChangedAttribute(ElementInterface $element, string $attribute): void
    {
        $this->data['elements'][$element::class]['changedAttributes'][$element->id][$attribute] = true;
    }

    public function addChangedAttributes(ElementInterface $element, array $attributes): void
    {
        foreach ($attributes as $attribute) {
            $this->addChangedAttribute($element, $attribute);
        }
    }

    public function addIsChangedByAttributes(ElementInterface $element, bool $isChangedByAttributes): void
    {
        $previousValue = $this->data['elements'][$element::class]['isChangedByAttributes'][$element->id] ?? true;

        $this->data['elements'][$element::class]['isChangedByAttributes'][$element->id] = $previousValue && $isChangedByAttributes;
    }

    public function addIsChangedByAssetFile(ElementInterface $element, bool $isChangedByAssetFile): void
    {
        if ($isChangedByAssetFile === true) {
            $this->data['elements'][$element::class]['isChangedByAssetFile'][$element->id] = true;
        }
    }

    private function getCombinedChanged(string $elementType, string $key): array
    {
        $combined = [];
        $valuesArray = $this->data['elements'][$elementType][$key] ?? [];

        foreach ($valuesArray as $valueArray) {
            foreach ($valueArray as $value => $bool) {
                /** @var string $value */
                $combined[$value] = true;
            }
        }

        return array_keys($combined);
    }
}
