<?php

namespace App\Modules\Group\Actions;

use App\Modules\Group\Models\Group;
use App\Support\PublicationIdentity;

class InactivationPublications
{
    public function snapshot(Group $group): array
    {
        return collect(PublicationIdentity::groups($group->publications()->notSuperseded()->orderBy('id')->get()))
            ->map(fn ($duplicates) => $this->row($duplicates))->all();
    }

    private function row(array $duplicates): array
    {
        $publication = $duplicates[0];
        return [
            'publication_ids' => array_map(fn ($p) => $p->uuid, $duplicates),
            'publication_id' => $publication->uuid,
            'pmid' => $publication->source === 'pmid' ? $publication->identifier : data_get($publication->meta, 'pmid.id'),
            'pmcid' => $publication->source === 'pmcid' ? $publication->identifier : data_get($publication->meta, 'pmcid.id'),
            'title' => $publication->meta['title'] ?? '',
            'pmc_compliant' => collect($duplicates)->contains(fn ($p) => $p->source === 'pmcid' || self::validPmcid(data_get($p->meta, 'pmcid.id')) || self::validPmcid(data_get($p->meta, 'ids.pmcid'))) ? 'yes' : 'no', // Inferred default only.
        ];
    }

    private static function validPmcid($value): bool
    {
        return is_string($value) && preg_match('~^(?:PMC[0-9]+|https?://(?:pmc\.ncbi\.nlm\.nih\.gov/articles|www\.ncbi\.nlm\.nih\.gov/pmc/articles)/PMC[0-9]+/?)$~i', trim($value)) === 1;
    }

    public function normalizeDraft(Group $group, array $answers): array
    {
        $defaults = collect($this->snapshot($group));
        foreach ($answers['publications'] ?? [] as $index => $row) {
            if (!is_array($row) || in_array($row['pmc_compliant'] ?? null, ['yes', 'no'], true)) continue;
            $current = $defaults->first(fn ($p) => in_array($row['publication_id'] ?? null, $p['publication_ids'], true));
            // Only normalize the answer, never refresh the list or acknowledgment on reads.
            $answers['publications'][$index]['pmc_compliant'] = $current['pmc_compliant'] ?? (self::validPmcid($row['pmcid'] ?? null) ? 'yes' : 'no');
        }
        return $answers;
    }

    public function signature(array $publications): array
    {
        $rows = array_map(fn ($p) => [
            'publication_id' => $p['publication_id'] ?? null, 'pmid' => $p['pmid'] ?? null,
            'pmcid' => $p['pmcid'] ?? null, 'title' => $p['title'] ?? '',
        ], array_filter($publications, 'is_array'));
        usort($rows, fn ($a, $b) => strcmp((string) $a['publication_id'], (string) $b['publication_id']));
        return $rows;
    }

    public function merge(Group $group, array $answers, array $previous = []): array
    {
        $current = $this->snapshot($group);
        $incoming = is_array($answers['publications'] ?? null) ? $answers['publications'] : [];
        $saved = is_array($previous['publications'] ?? null) ? $previous['publications'] : [];
        $archive = $previous['legacy_publications'] ?? [];
        foreach ($current as &$row) {
            // Keep answers when equivalent records collapse or the representative record changes.
            foreach ([$incoming, $saved, $archive] as $source) {
                $matches = collect($source)->filter(fn ($p) => is_array($p) && (
                    (!empty($p['publication_id']) && in_array($p['publication_id'], $row['publication_ids'], true))
                    || (!empty($p['pmid']) && (string) $p['pmid'] === (string) $row['pmid'])
                    || (!empty($p['pmcid']) && (string) $p['pmcid'] === (string) $row['pmcid'])
                    || (is_array($p['publication_ids'] ?? null) && array_intersect($p['publication_ids'], $row['publication_ids']))
                ));
                $match = $matches->first(fn ($p) => in_array($p['pmc_compliant'] ?? null, ['yes', 'no'], true));
                if ($match) {
                    $row['pmc_compliant'] = $match['pmc_compliant'];
                    break;
                }
            }
        }
        unset($row);
        // Keep old request-only/deleted publication entries for recovery, not as current group publications.
        $ids = array_column($current, 'publication_id');
        foreach (array_merge($incoming, $saved) as $old) {
            if (is_array($old) && !in_array($old['publication_id'] ?? null, $ids, true) && !in_array($old, $archive, true)) $archive[] = $old;
        }
        $changed = $this->signature($incoming) !== $this->signature($current);
        $answers['publications'] = $current;
        $answers['publications_acknowledged'] = $changed ? false : ($answers['publications_acknowledged'] ?? false);
        $answers['legacy_publications'] = $archive;
        return $answers;
    }
}
