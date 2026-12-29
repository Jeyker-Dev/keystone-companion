<?php

use App\Services\CriteriaEvidenceExtractor;

const SAMPLE_DIFF = <<<'DIFF'
diff --git a/app/Support/TaskCriteria.php b/app/Support/TaskCriteria.php
new file mode 100644
--- /dev/null
+++ b/app/Support/TaskCriteria.php
@@ -0,0 +1,2 @@
+<?php
+class TaskCriteria {}
diff --git a/tests/Unit/TaskCriteriaTest.php b/tests/Unit/TaskCriteriaTest.php
new file mode 100644
--- /dev/null
+++ b/tests/Unit/TaskCriteriaTest.php
@@ -0,0 +1,3 @@
+<?php
+it('parses checked and unchecked lines in order', function () {});
DIFF;

function criteriaBlock(string $json): string
{
    return "Done.\n\n```keystone-criteria\n{$json}\n```";
}

it('returns nothing when the agent gave no criteria block', function (): void {
    expect((new CriteriaEvidenceExtractor)->extract('All done, no block.', SAMPLE_DIFF))->toBe([]);
});

it('returns nothing when the block is not valid json', function (): void {
    expect((new CriteriaEvidenceExtractor)->extract(criteriaBlock('{nope'), SAMPLE_DIFF))->toBe([]);
});

it('keeps evidence that is a changed file path or a test name added in the diff', function (): void {
    $text = criteriaBlock(json_encode(['criteria' => [
        ['index' => 0, 'evidence' => ['app/Support/TaskCriteria.php', 'parses checked and unchecked lines in order']],
    ]]));

    expect((new CriteriaEvidenceExtractor)->extract($text, SAMPLE_DIFF))->toBe([
        ['index' => 0, 'evidence' => ['app/Support/TaskCriteria.php', 'parses checked and unchecked lines in order'], 'declared_not_covered' => false],
    ]);
});

it('drops self-reported evidence that the diff does not back up', function (): void {
    $text = criteriaBlock(json_encode(['criteria' => [
        ['index' => 0, 'evidence' => ['app/Missing.php', 'I did it, trust me']],
        ['index' => 1, 'evidence' => ['tests/Unit/TaskCriteriaTest.php']],
    ]]));

    expect((new CriteriaEvidenceExtractor)->extract($text, SAMPLE_DIFF))->toBe([
        ['index' => 0, 'evidence' => [], 'declared_not_covered' => false],
        ['index' => 1, 'evidence' => ['tests/Unit/TaskCriteriaTest.php'], 'declared_not_covered' => false],
    ]);
});

it('uses the last block and ignores entries with an invalid index', function (): void {
    $first = criteriaBlock(json_encode(['criteria' => [['index' => 0, 'evidence' => ['app/Support/TaskCriteria.php']]]]));
    $last = criteriaBlock(json_encode(['criteria' => [['index' => -1, 'evidence' => []], ['index' => 2, 'evidence' => ['tests/Unit/TaskCriteriaTest.php']]]]));

    expect((new CriteriaEvidenceExtractor)->extract($first."\n".$last, SAMPLE_DIFF))->toBe([
        ['index' => 2, 'evidence' => ['tests/Unit/TaskCriteriaTest.php'], 'declared_not_covered' => false],
    ]);
});

it('keeps no evidence when there is no diff', function (): void {
    $text = criteriaBlock(json_encode(['criteria' => [['index' => 0, 'evidence' => ['app/Support/TaskCriteria.php']]]]));

    expect((new CriteriaEvidenceExtractor)->extract($text, null))->toBe([['index' => 0, 'evidence' => [], 'declared_not_covered' => false]]);
});

it('flags a criterion the agent explicitly declared as not covered', function (): void {
    $text = criteriaBlock(json_encode(['criteria' => [
        ['index' => 0, 'covered' => false, 'evidence' => []],
        ['index' => 1, 'covered' => true, 'evidence' => []],
    ]]));

    expect((new CriteriaEvidenceExtractor)->extract($text, SAMPLE_DIFF))->toBe([
        ['index' => 0, 'evidence' => [], 'declared_not_covered' => true],
        ['index' => 1, 'evidence' => [], 'declared_not_covered' => false],
    ]);
});
