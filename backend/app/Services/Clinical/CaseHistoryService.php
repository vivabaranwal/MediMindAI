<?php

namespace App\Services\Clinical;

use App\Models\Encounter;
use App\Models\Outcome;
use App\Models\Patient;
use App\Models\Prescription;
use App\Services\Ai\ConsentService;
use Illuminate\Support\Collection;

/**
 * Read-only case history for the senior doctor:
 *  - the patient's own earlier, completed visits;
 *  - de-identified closed cases of OTHER patients whose diagnosis (or chief complaint) shares keywords
 *    with the current case. Plain keyword overlap: no AI, nothing inferred or invented.
 *
 * Diagnoses and complaints are encrypted at rest, so matching runs in PHP over a bounded window of
 * recent completed encounters.
 */
class CaseHistoryService
{
    public const DATA_CONSENT = 'data_collection';

    /** How many recent completed encounters are scanned for similar cases. */
    private const SCAN_LIMIT = 500;

    private const SIMILAR_LIMIT = 5;

    private const MIN_SCORE = 0.3;

    /** Words that say nothing about what the case is. */
    private const STOPWORDS = [
        'a', 'an', 'and', 'or', 'the', 'of', 'with', 'without', 'for', 'in', 'on', 'to', 'from', 'at', 'by', 'since',
        'left', 'right', 'bilateral', 'both', 'acute', 'chronic', 'mild', 'moderate', 'severe', 'suspected', 'probable',
        'possible', 'likely', 'query', 'rule', 'out', 'unspecified', 'nos', 'other', 'day', 'days', 'week', 'weeks',
        'month', 'months', 'year', 'years', 'history', 'hx', 'new', 'recurrent', 'episode', 'one', 'two', 'three',
        'four', 'five', 'six', 'seven', 'last', 'past', 'about', 'some', 'very', 'has', 'have', 'had', 'is',
        'was', 'are', 'not', 'no',
    ];

    /** Generic symptom words: they count toward the score but never make a match on their own. */
    private const WEAK = ['pain', 'ache', 'painful', 'swelling', 'infection', 'problem', 'issue', 'discomfort', 'symptom', 'fever'];

    public function __construct(protected ConsentService $consent)
    {
    }

    /**
     * The patient's earlier completed encounters, newest first, excluding the given one.
     *
     * @return array<int, array<string, mixed>>
     */
    public function previousVisits(Encounter $current, int $limit = 20): array
    {
        $encounters = Encounter::with(['appointment', 'doctor.user'])
            ->where('patient_id', $current->patient_id)
            ->where('id', '!=', $current->id)
            ->where('status', 'completed')
            ->orderByDesc('encounter_date')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        $signed = $this->signedPrescriptions($encounters->pluck('id'));

        return $encounters->map(function (Encounter $e) use ($signed) {
            $rx = $signed->get($e->id);
            $medicines = $this->medicineNames($rx);

            return [
                'encounter_id' => $e->id,
                'date' => $e->encounter_date?->toDateString(),
                'chief_complaint' => $e->appointment?->chief_complaint,
                'diagnosis' => $rx?->diagnosis,
                'doctor_name' => $e->doctor?->user?->name,
                'medicines' => $medicines,
                'prescription_summary' => $medicines ? implode(', ', $medicines) : null,
            ];
        })->values()->all();
    }

    /**
     * Closed cases of other consenting patients that share diagnosis keywords with this one,
     * best match first. De-identified: no names, codes, contact details or ids.
     *
     * @return array{query: array{source: ?string, terms: string[]}, cases: array<int, array<string, mixed>>}
     */
    public function similarCases(Encounter $current): array
    {
        $current->loadMissing('appointment');
        $currentRx = Prescription::where('encounter_id', $current->id)->orderByDesc('id')->first();

        [$source, $text] = $this->caseText($currentRx?->diagnosis, $current->appointment?->chief_complaint);
        $terms = $this->keywords($text);

        $result = ['query' => ['source' => $source, 'terms' => $terms], 'cases' => []];
        if (! $terms) {
            return $result;
        }

        $candidates = Encounter::with(['appointment', 'patient'])
            ->where('patient_id', '!=', $current->patient_id)
            ->where('status', 'completed')
            ->orderByDesc('completed_at')
            ->orderByDesc('id')
            ->limit(self::SCAN_LIMIT)
            ->get();

        $signed = $this->signedPrescriptions($candidates->pluck('id'));
        $consented = [];

        $scored = $candidates->map(function (Encounter $e) use ($terms, $signed, &$consented) {
            $rx = $signed->get($e->id);
            [$source, $text] = $this->caseText($rx?->diagnosis, $e->appointment?->chief_complaint);
            $theirs = $this->keywords($text);
            $shared = array_values(array_intersect($terms, $theirs));
            if (! $shared || ! array_diff($shared, self::WEAK)) {
                return null;
            }

            $score = count($shared) / count(array_unique(array_merge($terms, $theirs)));
            if ($score < self::MIN_SCORE || ! $e->patient) {
                return null;
            }

            $pid = $e->patient_id;
            $consented[$pid] ??= $this->consent->hasConsent($e->patient, self::DATA_CONSENT);
            if (! $consented[$pid]) {
                return null;
            }

            return ['score' => $score, 'encounter' => $e, 'rx' => $rx, 'source' => $source, 'shared' => $shared];
        })->filter()->sortByDesc('score')->take(self::SIMILAR_LIMIT)->values();

        $outcomes = Outcome::whereIn('encounter_id', $scored->pluck('encounter.id'))
            ->orderByDesc('id')->get()->groupBy('encounter_id')->map->first();

        $result['cases'] = $scored->map(function (array $m) use ($outcomes) {
            /** @var Encounter $e */
            $e = $m['encounter'];
            $rx = $m['rx'];

            return [
                'age_band' => $this->ageBand($e->patient),
                'sex' => $e->patient->gender ?: null,
                'diagnosis' => $rx?->diagnosis,
                'chief_complaint' => $rx?->diagnosis ? null : $e->appointment?->chief_complaint,
                'matched_on' => $m['source'],
                'matched_terms' => $m['shared'],
                'medicines' => $this->medicineNames($rx),
                'follow_up_advised' => (bool) $rx?->followup_date,
                'outcome' => $outcomes->get($e->id)?->treatment_worked,
                'visit_month' => ($e->encounter_date ?? $e->completed_at)?->format('Y-m'),
            ];
        })->all();

        return $result;
    }

    /**
     * Lower-case keyword set: letters only, stop words dropped, simple plural folding.
     *
     * @return string[]
     */
    public function keywords(?string $text): array
    {
        $words = preg_split('/[^a-z]+/', mb_strtolower((string) $text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $out = [];
        foreach ($words as $w) {
            if (strlen($w) < 3 || in_array($w, self::STOPWORDS, true)) {
                continue;
            }
            if (strlen($w) > 4 && str_ends_with($w, 's') && ! str_ends_with($w, 'ss') && ! str_ends_with($w, 'is')) {
                $w = substr($w, 0, -1);
            }
            $out[$w] = true;
        }

        return array_keys($out);
    }

    /** @return array{0: ?string, 1: ?string} [source, text] */
    private function caseText(?string $diagnosis, ?string $complaint): array
    {
        if (trim((string) $diagnosis) !== '') {
            return ['diagnosis', $diagnosis];
        }
        if (trim((string) $complaint) !== '') {
            return ['chief_complaint', $complaint];
        }

        return [null, null];
    }

    private function ageBand(Patient $patient): ?string
    {
        $age = $patient->age ?? $patient->date_of_birth?->age;
        if ($age === null || $age < 0) {
            return null;
        }
        $low = intdiv((int) $age, 10) * 10;

        return $low . '-' . ($low + 9);
    }

    /** @return Collection<int, Prescription> latest signed prescription per encounter id */
    private function signedPrescriptions(Collection $encounterIds): Collection
    {
        if ($encounterIds->isEmpty()) {
            return collect();
        }

        return Prescription::whereIn('encounter_id', $encounterIds)
            ->where('doctor_approved', true)
            ->orderByDesc('id')
            ->get()
            ->groupBy('encounter_id')
            ->map->first();
    }

    /** @return string[] */
    private function medicineNames(?Prescription $rx): array
    {
        return collect($rx?->medicines ?? [])
            ->map(fn ($m) => trim((string) (is_array($m) ? ($m['name'] ?? '') : $m)))
            ->filter()
            ->values()
            ->all();
    }
}
