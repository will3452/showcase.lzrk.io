<div
    style="display: grid; grid-template-columns: minmax(0, 1fr); gap: 1.25rem; min-width: 0"
    x-data="{
        message: '',
        showCommand: false,
        async copyCommand(field) {
            try {
                await navigator.clipboard.writeText(field.value)
                this.message = 'Setup command copied.'
            } catch {
                this.showCommand = true
                this.message = 'Use your browser’s Copy command to copy the selected text.'
                this.$nextTick(() => {
                    field.focus()
                    field.select()
                })
            }
        },
    }"
>
    @include('filament.ticket-agents.issued-token')

    <x-filament::section id="hermes-setup">
        <x-slot name="heading">Hermes setup</x-slot>
        <x-slot name="description">Open your project folder on Ubuntu and run the copied command as the user who runs Hermes. The installer uses the agent token already on that host.</x-slot>

        <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 0.75rem">
            <x-filament::button type="button" x-on:click="copyCommand($refs.command)">
                Copy setup command
            </x-filament::button>
            <span role="status" x-text="message"></span>
        </div>

        <div x-show="showCommand" x-cloak style="margin-top: 1rem">
            <x-filament::input.wrapper class="fi-fo-textarea">
                <textarea
                    x-ref="command"
                    rows="10"
                    readonly
                    aria-label="Hermes setup command"
                    style="width: 100%; min-width: 0; box-sizing: border-box; resize: vertical"
                >{{ $setupCommand }}</textarea>
            </x-filament::input.wrapper>
        </div>
    </x-filament::section>
</div>
