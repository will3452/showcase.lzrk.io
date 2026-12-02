<div
    wire:ignore
    x-data="{ token: '', message: '' }"
    x-on:ticket-agent-token-issued.window="token = $event.detail.token; message = ''; $nextTick(() => $el.querySelector('input')?.focus())"
    x-cloak
    x-show="token !== ''"
>
    <x-filament::section>
        <x-slot name="heading">Agent token</x-slot>
        <x-slot name="description">Copy this token into the worker's secret configuration. It is shown once.</x-slot>

        <x-filament::input.wrapper>
            <x-filament::input type="text" aria-label="New agent token" readonly x-bind:value="token" x-on:focus="$el.select()" />
        </x-filament::input.wrapper>
        <p x-text="message" aria-live="polite"></p>

        <x-slot name="footer">
            <x-filament::button
                x-on:click="navigator.clipboard
                    ? navigator.clipboard.writeText(token).then(() => { message = 'Copied' }).catch(() => { message = 'Select and copy the token manually.' })
                    : message = 'Select and copy the token manually.'"
            >
                Copy token
            </x-filament::button>
            <x-filament::button color="gray" x-on:click="token = ''; message = ''">Dismiss</x-filament::button>
        </x-slot>
    </x-filament::section>
</div>
