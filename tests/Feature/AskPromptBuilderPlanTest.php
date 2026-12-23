<?php

use App\Data\CompanionAskDetailData;
use App\Services\AskPromptBuilder;
use App\Services\KeystoneClient;
use Illuminate\Support\Facades\Http;

function askWithPlan(?int $taskId, array $planSteps): CompanionAskDetailData
{
    return new CompanionAskDetailData(
        id: 10,
        conversationId: 1,
        projectId: 7,
        status: 'pending',
        projectContext: 'Project context.',
        history: [],
        question: 'We decided to drop the migration.',
        previousAssistantMessageId: null,
        taskId: $taskId,
        planSteps: $planSteps,
    );
}

it('adds the keystone-plan instruction and the current steps to the first prompt when the ask has a task', function (): void {
    $prompt = (new AskPromptBuilder)->build(askWithPlan(5, ['Write the migration', 'Add the tests']));

    expect($prompt)
        ->toContain('```keystone-plan')
        ->toContain('- Write the migration')
        ->toContain('- Add the tests');
});

it('does not add plan instructions to the first prompt when the ask has no task', function (): void {
    $prompt = (new AskPromptBuilder)->build(askWithPlan(null, []));

    expect($prompt)->not->toContain('keystone-plan');
});

it('sends the refreshed steps with each follow-up when the ask has a task', function (): void {
    $followUp = (new AskPromptBuilder)->buildFollowUp(askWithPlan(5, ['Write the migration']));

    expect($followUp)
        ->toContain('- Write the migration')
        ->toContain('We decided to drop the migration.');
});

it('keeps the follow-up as only the question when the ask has no task', function (): void {
    $followUp = (new AskPromptBuilder)->buildFollowUp(askWithPlan(null, []));

    expect($followUp)->toBe('We decided to drop the migration.');
});

it('reads task_id and plan_steps from the ask payload', function (): void {
    Http::fake([
        '*/api/companion/asks/10' => Http::response(['ask' => [
            'id' => 10,
            'ai_conversation_id' => 1,
            'project_id' => 7,
            'status' => 'pending',
            'project_context' => 'Project context.',
            'history' => [],
            'question' => 'We decided to drop the migration.',
            'previous_assistant_message_id' => null,
            'task_id' => 5,
            'plan_steps' => ['Write the migration', '  ', 'Add the tests'],
        ]]),
    ]);

    $ask = app(KeystoneClient::class)->getAsk('https://keystone.test', 'token', 10);

    expect($ask->taskId)->toBe(5)
        ->and($ask->planSteps)->toBe(['Write the migration', 'Add the tests']);
});
