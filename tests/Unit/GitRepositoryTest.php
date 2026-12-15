<?php

use App\Services\GitRepository;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    $this->repoDir = createTempTestDir('keystone-companion-git-repo');
    $this->git = new GitRepository;

    (new Process(['git', 'init', '-b', 'main', $this->repoDir]))->mustRun();
    (new Process(['git', '-C', $this->repoDir, 'config', 'user.email', 'test@example.com']))->mustRun();
    (new Process(['git', '-C', $this->repoDir, 'config', 'user.name', 'Test User']))->mustRun();

    file_put_contents($this->repoDir.'/README.md', "# Demo\n");
    (new Process(['git', '-C', $this->repoDir, 'add', 'README.md']))->mustRun();
    (new Process(['git', '-C', $this->repoDir, 'commit', '-m', 'Initial commit']))->mustRun();

    $this->baseCommit = $this->git->headCommit($this->repoDir);
});

afterEach(function (): void {
    removeTempTestDir($this->repoDir ?? null);
});

it('commits a modified task file without committing excluded agent config paths', function (): void {
    file_put_contents($this->repoDir.'/README.md', "# Demo\n\nUpdated.\n");
    mkdir($this->repoDir.'/.atl', 0700, true);
    file_put_contents($this->repoDir.'/.atl/skill-registry.md', "# Skills\n");
    file_put_contents($this->repoDir.'/.atl/.skill-registry.cache.json', "{}\n");
    mkdir($this->repoDir.'/.opencode', 0700, true);
    file_put_contents($this->repoDir.'/.opencode/opencode.json', "{}\n");

    $committed = $this->git->commitAllIfChanged($this->repoDir, 'chore(keystone): agent run 1');

    $committedFiles = array_values(array_filter(
        explode("\n", trim((new Process(['git', '-C', $this->repoDir, 'show', '--name-only', '--pretty=', 'HEAD']))->mustRun()->getOutput())),
        static fn (string $line): bool => $line !== '',
    ));

    expect($committed)->toBeTrue()
        ->and($this->git->headCommit($this->repoDir))->not->toBe($this->baseCommit)
        ->and($committedFiles)->toBe(['README.md']);
});

it('keeps excluded agent config files on disk and untracked after committing', function (): void {
    file_put_contents($this->repoDir.'/README.md', "# Demo\n\nUpdated.\n");
    mkdir($this->repoDir.'/.atl', 0700, true);
    file_put_contents($this->repoDir.'/.atl/skill-registry.md', "# Skills\n");
    mkdir($this->repoDir.'/.opencode', 0700, true);
    file_put_contents($this->repoDir.'/.opencode/opencode.json', "{\"model\":\"test\"}\n");

    $committed = $this->git->commitAllIfChanged($this->repoDir, 'chore(keystone): agent run 2');

    $trackedExcluded = trim((new Process(['git', '-C', $this->repoDir, 'ls-files', '.atl', '.opencode']))->mustRun()->getOutput());

    expect($committed)->toBeTrue()
        ->and(is_file($this->repoDir.'/.atl/skill-registry.md'))->toBeTrue()
        ->and(file_get_contents($this->repoDir.'/.atl/skill-registry.md'))->toBe("# Skills\n")
        ->and(is_file($this->repoDir.'/.opencode/opencode.json'))->toBeTrue()
        ->and(file_get_contents($this->repoDir.'/.opencode/opencode.json'))->toBe("{\"model\":\"test\"}\n")
        ->and($trackedExcluded)->toBe('');
});

it('returns false and creates no commit when only excluded paths changed', function (): void {
    mkdir($this->repoDir.'/.atl', 0700, true);
    file_put_contents($this->repoDir.'/.atl/skill-registry.md', "# Skills\n");
    file_put_contents($this->repoDir.'/.atl/.skill-registry.cache.json', "{}\n");
    mkdir($this->repoDir.'/.opencode', 0700, true);
    file_put_contents($this->repoDir.'/.opencode/opencode.json', "{}\n");

    $committed = $this->git->commitAllIfChanged($this->repoDir, 'chore(keystone): agent run 3');

    expect($committed)->toBeFalse()
        ->and($this->git->headCommit($this->repoDir))->toBe($this->baseCommit);
});

it('commits a new file in the task directory', function (): void {
    file_put_contents($this->repoDir.'/HELLO.txt', "hello world\n");

    $committed = $this->git->commitAllIfChanged($this->repoDir, 'chore(keystone): agent run 4');

    $committedFiles = array_values(array_filter(
        explode("\n", trim((new Process(['git', '-C', $this->repoDir, 'show', '--name-only', '--pretty=', 'HEAD']))->mustRun()->getOutput())),
        static fn (string $line): bool => $line !== '',
    ));

    expect($committed)->toBeTrue()
        ->and($committedFiles)->toBe(['HELLO.txt']);
});

it('commits a deleted tracked file as a deletion', function (): void {
    unlink($this->repoDir.'/README.md');

    $committed = $this->git->commitAllIfChanged($this->repoDir, 'chore(keystone): agent run 5');

    $nameStatus = trim((new Process(['git', '-C', $this->repoDir, 'show', '--name-status', '--pretty=', 'HEAD']))->mustRun()->getOutput());

    expect($committed)->toBeTrue()
        ->and($nameStatus)->toBe("D\tREADME.md");
});

it('excludes agent config paths from diffStat and unifiedDiff', function (): void {
    file_put_contents($this->repoDir.'/README.md', "# Demo\nAdded line\n");
    mkdir($this->repoDir.'/.atl', 0700, true);
    file_put_contents($this->repoDir.'/.atl/skill-registry.md', "# Skills\nline 2\nline 3\n");
    mkdir($this->repoDir.'/.opencode', 0700, true);
    file_put_contents($this->repoDir.'/.opencode/opencode.json', "{\n  \"a\": 1\n}\n");

    $this->git->commitAllIfChanged($this->repoDir, 'chore(keystone): agent run 6');

    $stat = $this->git->diffStat($this->repoDir, $this->baseCommit);
    $diff = $this->git->unifiedDiff($this->repoDir, $this->baseCommit);

    expect($stat)->toBe([
        'files' => 1,
        'insertions' => 1,
        'deletions' => 0,
    ])
        ->and($diff)->toContain('README.md')
        ->and($diff)->not->toContain('.atl')
        ->and($diff)->not->toContain('.opencode');
});

it('does not exclude paths that only start with an excluded prefix', function (): void {
    mkdir($this->repoDir.'/.atlas', 0700, true);
    file_put_contents($this->repoDir.'/.atlas/notes.md', "# Notes\n");

    $committed = $this->git->commitAllIfChanged($this->repoDir, 'chore(keystone): agent run 7');

    $committedFiles = array_values(array_filter(
        explode("\n", trim((new Process(['git', '-C', $this->repoDir, 'show', '--name-only', '--pretty=', 'HEAD']))->mustRun()->getOutput())),
        static fn (string $line): bool => $line !== '',
    ));

    expect($committed)->toBeTrue()
        ->and($committedFiles)->toBe(['.atlas/notes.md'])
        ->and($this->git->diffStat($this->repoDir, $this->baseCommit))->toBe([
            'files' => 1,
            'insertions' => 1,
            'deletions' => 0,
        ]);
});
