<?php

namespace App\Services;

/**
 * Reads the keystone-criteria block of the agent's final text and keeps only evidence the diff backs up.
 */
class CriteriaEvidenceExtractor
{
    public const string FENCE_TAG = 'keystone-criteria';

    private const int MAX_EVIDENCE_PER_CRITERION = 10;

    private const int MAX_EVIDENCE_LENGTH = 300;

    private const int MIN_TEST_NAME_LENGTH = 4;

    /**
     * @return list<array{index: int, evidence: list<string>, declared_not_covered: bool}>
     */
    public function extract(string $agentText, ?string $diff): array
    {
        $entries = $this->lastBlockEntries($agentText);

        if ($entries === []) {
            return [];
        }

        $changedPaths = $this->changedPaths((string) $diff);
        $addedLines = $this->addedLines((string) $diff);
        $result = [];

        foreach ($entries as $entry) {
            if (! is_array($entry) || ! is_int($entry['index'] ?? null) || $entry['index'] < 0) {
                continue;
            }

            $result[] = [
                'index' => $entry['index'],
                'evidence' => $this->verifiedEvidence($entry['evidence'] ?? [], $changedPaths, $addedLines),
                'declared_not_covered' => ($entry['covered'] ?? null) === false,
            ];
        }

        return $result;
    }

    /**
     * @return list<mixed>
     */
    private function lastBlockEntries(string $agentText): array
    {
        $pattern = '/```'.preg_quote(self::FENCE_TAG, '/').'\s*\R(.*?)\R```/s';

        if (preg_match_all($pattern, $agentText, $matches) < 1) {
            return [];
        }

        $decoded = json_decode((string) end($matches[1]), true);

        return is_array($decoded) && is_array($decoded['criteria'] ?? null)
            ? array_values($decoded['criteria'])
            : [];
    }

    /**
     * @param  list<string>  $changedPaths
     * @param  list<string>  $addedLines
     * @return list<string>
     */
    private function verifiedEvidence(mixed $candidates, array $changedPaths, array $addedLines): array
    {
        if (! is_array($candidates)) {
            return [];
        }

        $verified = [];

        foreach ($candidates as $candidate) {
            $candidate = is_string($candidate) ? trim($candidate) : '';

            if ($candidate === '' || strlen($candidate) > self::MAX_EVIDENCE_LENGTH || in_array($candidate, $verified, true)) {
                continue;
            }

            if ($this->isBackedByDiff($candidate, $changedPaths, $addedLines)) {
                $verified[] = $candidate;
            }

            if (count($verified) === self::MAX_EVIDENCE_PER_CRITERION) {
                break;
            }
        }

        return $verified;
    }

    /**
     * @param  list<string>  $changedPaths
     * @param  list<string>  $addedLines
     */
    private function isBackedByDiff(string $evidence, array $changedPaths, array $addedLines): bool
    {
        if (in_array($evidence, $changedPaths, true)) {
            return true;
        }

        if (strlen($evidence) < self::MIN_TEST_NAME_LENGTH) {
            return false;
        }

        foreach ($addedLines as $line) {
            if (str_contains($line, $evidence)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function changedPaths(string $diff): array
    {
        preg_match_all('/^\+\+\+ b\/(.+)$/m', $diff, $matches);

        return array_values($matches[1]);
    }

    /**
     * @return list<string>
     */
    private function addedLines(string $diff): array
    {
        preg_match_all('/^\+(?!\+\+ )(.*)$/m', $diff, $matches);

        return array_values($matches[1]);
    }
}
