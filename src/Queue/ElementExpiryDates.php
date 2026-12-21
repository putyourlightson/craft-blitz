<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Queue;

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Entry\Elements\Entry;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Date;
use PutYourLightsOn\Blitz\Element\TrackedQueries;
use PutYourLightsOn\Blitz\Settings;

readonly class ElementExpiryDates
{
    public function __construct(
        private RefreshPages $refresh,
        private SiteUris $uris,
        private TrackedQueries $queries,
        private Settings $settings,
    ) {
    }

    public function save(Entry $entry): void
    {
        if ($entry->getIsDraft() || $entry->getIsRevision()) {
            return;
        }

        $this->saveNextDate($entry->id, $entry->postDate, $entry->getExpiryDate());
    }

    public function generate(): void
    {
        DB::table(Table::ENTRIES . ' as entry')
            ->join(Table::ELEMENTS . ' as element', 'element.id', '=', 'entry.id')
            ->whereNull('element.draftId')
            ->whereNull('element.revisionId')
            ->whereNull('element.dateDeleted')
            ->where(fn($query) => $query->where('entry.postDate', '>', now())->orWhere('entry.expiryDate', '>', now()))
            ->select(['entry.id', 'entry.postDate', 'entry.expiryDate'])
            ->chunkById(100, function($rows): void {
                foreach ($rows as $row) {
                    $this->saveNextDate($row->id, $row->postDate, $row->expiryDate);
                }
            }, 'entry.id', 'id');
    }

    public function refresh(bool $includeExpiredPages = false): void
    {
        $affected = [];
        $processed = [];
        if ($includeExpiredPages) {
            foreach ($this->uris->expired() as $siteUri) {
                $affected[$siteUri->siteId . ':' . $siteUri->uri] = $siteUri;
            }
        }

        DB::table('blitz_elementexpirydates')
            ->where('expiryDate', '<=', now())
            ->chunkById(100, function($rows) use (&$affected, &$processed): void {
                $ids = $rows->pluck('elementId')->all();
                $elements = Entry::find()->id($ids)->siteId('*')->unique()->status(null)->all();
                foreach ($elements as $element) {
                    foreach ($this->queries->affectedUris($element, ['element::' . $element->id], includeLocalized: true) as $siteUri) {
                        $affected[$siteUri->siteId . ':' . $siteUri->uri] = $siteUri;
                    }
                }
                $missingIds = array_diff($ids, array_column($elements, 'id'));
                foreach ($this->uris->tagged(array_map(fn(int $id) => 'element::' . $id, $missingIds)) as $siteUri) {
                    $affected[$siteUri->siteId . ':' . $siteUri->uri] = $siteUri;
                }
                array_push($processed, ...$ids);
            }, 'elementId');

        $this->refresh->refresh(
            array_values($affected),
            forceGenerate: $includeExpiredPages && !$this->settings->shouldClearOnRefresh(),
        );
        foreach (array_chunk($processed, 100) as $ids) {
            $entries = DB::table(Table::ENTRIES)->whereIn('id', $ids)->get(['id', 'postDate', 'expiryDate']);
            foreach ($entries as $entry) {
                $this->saveNextDate($entry->id, $entry->postDate, $entry->expiryDate);
            }
        }
    }

    private function saveNextDate(int $elementId, DateTimeInterface|string|null $postDate, DateTimeInterface|string|null $expiryDate): void
    {
        $now = now();
        foreach ([$postDate, $expiryDate] as $value) {
            if ($value !== null && ($date = Date::parse($value)) > $now) {
                DB::table('blitz_elementexpirydates')->upsert(
                    ['elementId' => $elementId, 'expiryDate' => $date],
                    ['elementId'],
                    ['expiryDate'],
                );

                return;
            }
        }
        DB::table('blitz_elementexpirydates')->where('elementId', $elementId)->delete();
    }
}
