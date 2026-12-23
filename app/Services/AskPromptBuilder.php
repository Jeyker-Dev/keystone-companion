<?php

namespace App\Services;

use App\Data\CompanionAskDetailData;

class AskPromptBuilder
{
    public const int MAX_PROJECT_CONTEXT_BYTES = 4096;

    private const string TRUNCATION_SUFFIX = "\n...(truncated)";

    private const string PLAN_FENCE_TAG = 'keystone-plan';

    public function build(CompanionAskDetailData $ask): string
    {
        $sections = [
            implode("\n", [
                "You are Keystone's project assistant answering a question about this project.",
                'You are running in read-only mode in the linked repository. Use the compact project context below as a starting point and read files in the repository for full details, without modifying files or running commands.',
                'Cite Keystone sources (for example ADR-001, Task #12, or notebook page titles) or repository-relative file paths when relevant.',
                'Do not emit file:// links; refer to repository-relative paths directly.',
            ]),
            "## Project Context\n\n".$this->compactProjectContext($ask->projectContext),
        ];

        if ($ask->history !== []) {
            $historyLines = array_map(
                static fn (array $turn): string => ucfirst($turn['role']).":\n".$turn['content'],
                $ask->history,
            );
            $sections[] = "## Conversation History\n\n".implode("\n\n", $historyLines);
        }

        if ($ask->taskId !== null) {
            $sections[] = $this->planSection($ask->planSteps);
        }

        $sections[] = "## Question\n\n".trim($ask->question);

        return implode("\n\n", $sections);
    }

    public function buildFollowUp(CompanionAskDetailData $ask): string
    {
        $question = trim($ask->question);

        if ($ask->taskId === null) {
            return $question;
        }

        return implode("\n\n", [
            $this->planSection($ask->planSteps),
            "## Question\n\n".$question,
        ]);
    }

    /**
     * @param  list<string>  $planSteps
     */
    private function planSection(array $planSteps): string
    {
        $stepLines = array_map(static fn (string $title): string => '- '.$title, $planSteps);
        $currentSteps = $stepLines === [] ? '(none)' : implode("\n", $stepLines);

        return implode("\n", [
            '## Task Plan',
            'This conversation is about a task. If a decision in this conversation changes the task plan, end your reply with a `'.self::PLAN_FENCE_TAG.'` fenced JSON block that lists only the changed steps.',
            'Use an existing step title exactly as written below to update that step. Use a new title to add a step. Copy titles character for character; do not translate them.',
            'Allowed status values: `pending`, `in_progress`, `completed`. Do not write anything after the closing fence. If the plan did not change, do not include the block.',
            "Current plan steps:\n".$currentSteps,
            '```'.self::PLAN_FENCE_TAG,
            '{',
            '  "steps": [',
            '    {"title": "Exact step title", "status": "completed"}',
            '  ]',
            '}',
            '```',
        ]);
    }

    private function compactProjectContext(string $rawContext): string
    {
        $trimmed = trim($rawContext);

        if ($trimmed === '') {
            return '(No project context provided.)';
        }

        if (strlen($trimmed) <= self::MAX_PROJECT_CONTEXT_BYTES) {
            return $trimmed;
        }

        $budget = max(0, self::MAX_PROJECT_CONTEXT_BYTES - strlen(self::TRUNCATION_SUFFIX));
        $truncated = rtrim(mb_strcut($trimmed, 0, $budget, 'UTF-8'));

        return $truncated.self::TRUNCATION_SUFFIX;
    }
}
