<?php

namespace App\Services;

use App\Data\CompanionAskDetailData;

class AskPromptBuilder
{
    public const int MAX_PROJECT_CONTEXT_BYTES = 4096;

    private const string TRUNCATION_SUFFIX = "\n...(truncated)";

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

        $sections[] = "## Question\n\n".trim($ask->question);

        return implode("\n\n", $sections);
    }

    public function buildFollowUp(CompanionAskDetailData $ask): string
    {
        return trim($ask->question);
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
