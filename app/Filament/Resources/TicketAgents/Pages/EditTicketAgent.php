<?php

namespace App\Filament\Resources\TicketAgents\Pages;

use App\Filament\Resources\TicketAgents\TicketAgentResource;
use App\Models\TicketAgent;
use App\Support\HermesSetupCommand;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Contracts\View\View;

/** @extends EditRecord<TicketAgent> */
class EditTicketAgent extends EditRecord
{
    protected static string $resource = TicketAgentResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        return [
            'name' => $this->getRecord()->name,
            'ticket_types' => $this->getRecord()->allowedTypes(),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        return TicketAgentResource::agentAttributes($data);
    }

    public function getFooter(): ?View
    {
        return view('filament.ticket-agents.edit-footer', [
            'setupCommand' => HermesSetupCommand::forAgent($this->getRecord()),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('issueToken')
                ->label(fn (): string => $this->hasActiveToken() ? 'Rotate token' : 'Issue token')
                ->authorize(fn (): bool => TicketAgentResource::canEdit($this->getRecord()))
                ->requiresConfirmation()
                ->modalDescription(fn (): string => $this->hasActiveToken()
                    ? 'The new credential replaces the current one. Update the worker with the new token.'
                    : 'Create a token for this agent. You can copy it when it is issued.')
                ->action(function (): void {
                    TicketAgentResource::authorizeEdit($this->getRecord());
                    $token = $this->getRecord()->issueToken();

                    $this->dispatch('ticket-agent-token-issued', token: $token);
                }),
            Action::make('revokeToken')
                ->label('Revoke token')
                ->authorize(fn (): bool => TicketAgentResource::canEdit($this->getRecord()))
                ->color('danger')
                ->visible(fn (): bool => $this->hasActiveToken())
                ->requiresConfirmation()
                ->modalDescription('This credential will stop authenticating to the ticket queue.')
                ->action(function (): void {
                    TicketAgentResource::authorizeEdit($this->getRecord());
                    $this->getRecord()->revokeToken();

                    Notification::make()->success()->title('Token revoked')->send();
                }),
        ];
    }

    private function hasActiveToken(): bool
    {
        return $this->getRecord()->token_hash !== null && $this->getRecord()->revoked_at === null;
    }
}
