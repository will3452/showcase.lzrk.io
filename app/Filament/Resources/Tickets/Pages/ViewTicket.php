<?php

namespace App\Filament\Resources\Tickets\Pages;

use App\Exceptions\TicketQueueConflict;
use App\Filament\Resources\Tickets\TicketResource;
use App\Models\Ticket;
use App\Services\TicketQueue;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;

/** @extends ViewRecord<Ticket> */
class ViewTicket extends ViewRecord
{
    protected static string $resource = TicketResource::class;

    public function mount(int|string $record): void
    {
        parent::mount($record);

        app(TicketQueue::class)->expireClaims();
        $this->getRecord()->refresh();
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->attemptAction('approvePlan', 'Approve & queue BUILD', Ticket::STATUS_FOR_REVIEW, 'plan_markdown', Ticket::TYPE_PLAN)
                ->modalDescription('Approve the plan shown here and queue a linked BUILD with the same instructions.')
                ->action(function (array $data, Action $action, TicketQueue $queue): void {
                    $build = $this->runAttemptAction($action, fn (): Ticket => $queue->approvePlan($this->getRecord(), (int) $data['attempt_id']), 'BUILD queued');

                    $this->redirect(TicketResource::getUrl('view', ['record' => $build]));
                }),
            $this->attemptAction('closeBuild', 'Close ticket', Ticket::STATUS_FOR_REVIEW, 'summary', Ticket::TYPE_BUILD)
                ->modalDescription('Accept the result of this attempt and close the BUILD ticket.')
                ->action(function (array $data, Action $action, TicketQueue $queue): void {
                    $this->runAttemptAction($action, fn (): Ticket => $queue->closeBuild($this->getRecord(), (int) $data['attempt_id']), 'Ticket closed');
                }),
            $this->attemptAction('requeueBlocked', 'Return to queue', Ticket::STATUS_BLOCKED, 'reason')
                ->modalDescription('Make this ticket available for another attempt after you address the blocker.')
                ->action(function (array $data, Action $action, TicketQueue $queue): void {
                    $this->runAttemptAction($action, fn (): Ticket => $queue->requeueBlocked($this->getRecord(), (int) $data['attempt_id']), 'Ticket returned to the queue');
                }),
        ];
    }

    private function attemptAction(string $name, string $label, string $status, string $resultField, ?string $type = null): Action
    {
        return Action::make($name)
            ->label($label)
            ->authorize(fn (): bool => TicketResource::canView($this->getRecord()))
            ->visible(fn (): bool => $this->getRecord()->status === $status
                && ($type === null || $this->getRecord()->type === $type))
            ->modalSubmitActionLabel($label)
            ->fillForm(function () use ($resultField): array {
                $attempt = $this->getRecord()->latestAttempt()->first();

                return [
                    'attempt_id' => $attempt?->id,
                    'reviewed_result' => $attempt?->result[$resultField] ?? '',
                ];
            })
            ->schema([
                Hidden::make('attempt_id')->required()->rule('integer'),
                Textarea::make('reviewed_result')->label('Result for this attempt')->rows(10)->readOnly()->dehydrated(false),
            ]);
    }

    private function runAttemptAction(Action $action, Closure $operation, string $success): Ticket
    {
        TicketResource::authorizeView($this->getRecord());

        try {
            $result = $operation();
        } catch (TicketQueueConflict $exception) {
            Notification::make()->danger()->title('Ticket changed')->body($exception->getMessage())->send();
            $this->getRecord()->refresh();
            $action->halt();
        }

        $this->getRecord()->refresh();
        Notification::make()->success()->title($success)->send();

        return $result;
    }
}
