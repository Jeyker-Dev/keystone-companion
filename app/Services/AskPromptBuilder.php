<?php

namespace App\Services;

use App\Data\CompanionAskDetailData;

class AskPromptBuilder
{
    public function build(CompanionAskDetailData $ask): string
    {
        $sections = [
            implode("\n", [
                "You are Keystone's project assistant answering a question about this project.",
                'You are running in read-only mode in the linked repository. Use the Keystone project context below and inspect repository files when helpful, without modifying files or running commands.',
                'Cite Keystone sources (for example ADR-001, Task #12, or notebook page titles) or repository-relative file paths when relevant.',
                'Do not emit file:// links; refer to repository-relative paths directly.',
            ]),
            "## Project Context\n\n".(trim($ask->projectContext) !== '' ? trim($ask->projectContext) : '(No project context provided.)'),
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
}
