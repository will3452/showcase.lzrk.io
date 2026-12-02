<div
    style="display: grid; grid-template-columns: minmax(0, 1fr); gap: 1.25rem; min-width: 0"
    x-data="{
        message: '',
        async copyPrompt(field, preview) {
            try {
                await navigator.clipboard.writeText(field.value)
                this.message = 'Prompt copied.'
            } catch {
                preview.open = true
                field.focus()
                field.select()
                this.message = 'Use your browser’s Copy command to copy the selected prompt.'
            }
        },
    }"
>
    @include('filament.ticket-agents.issued-token')

    <x-filament::section id="hermes-setup">
        <x-slot name="heading">Hermes setup</x-slot>
        <x-slot name="description">Paste the installation prompt into Hermes. Store the agent token in the worker’s secret configuration.</x-slot>

        <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 0.75rem">
            <x-filament::button type="button" x-on:click="copyPrompt($refs.prompt, $refs.preview)">
                Copy installation prompt
            </x-filament::button>
            <span role="status" x-text="message"></span>
        </div>

        <details x-ref="preview" style="margin-top: 1rem">
            <summary style="cursor: pointer">Preview prompt</summary>
            <div style="margin-top: 0.75rem">
                <x-filament::input.wrapper class="fi-fo-textarea">
                    <textarea
                        x-ref="prompt"
                        rows="10"
                        readonly
                        aria-label="Hermes installation prompt"
                        style="width: 100%; min-width: 0; box-sizing: border-box; resize: vertical"
                    >{{ $setupPrompt }}</textarea>
                </x-filament::input.wrapper>
            </div>
        </details>
    </x-filament::section>
</div>
