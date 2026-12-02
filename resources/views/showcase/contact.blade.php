<section class="page-section contact-section" id="contact" aria-labelledby="contact-heading">
    <div>
        <h2 id="contact-heading">Contact</h2>
        <p class="section-description">Have a role or project in mind? Send me a message.</p>
        @if (filled($profile['contact_url'] ?? null))
            <x-showcase-link class="text-link alternate-contact" :href="$profile['contact_url']">Other ways to reach me</x-showcase-link>
        @endif
    </div>

    <form action="{{ route('contact.send') }}" method="post" class="contact-form">
        @csrf
        @if (session('contact_status'))
            <p class="form-status" role="status" tabindex="-1" autofocus>{{ session('contact_status') }}</p>
        @endif
        @error('contact')
            <p class="form-error" role="alert" tabindex="-1" autofocus>{{ $message }}</p>
        @enderror
        @if ($errors->hasAny(['name', 'email', 'message']))
            <p class="form-error" role="alert" tabindex="-1" autofocus>Check the highlighted fields and try again.</p>
        @endif

        <div class="contact-fields">
            <div class="form-field">
                <label for="contact-name">Name</label>
                <input id="contact-name" name="name" value="{{ old('name') }}" autocomplete="name" maxlength="120" required
                    @error('name') aria-invalid="true" aria-describedby="contact-name-error" @enderror>
                @error('name')
                    <p class="form-error" id="contact-name-error">{{ $message }}</p>
                @enderror
            </div>
            <div class="form-field">
                <label for="contact-email">Email</label>
                <input type="email" id="contact-email" name="email" value="{{ old('email') }}" autocomplete="email" maxlength="254" required
                    @error('email') aria-invalid="true" aria-describedby="contact-email-error" @enderror>
                @error('email')
                    <p class="form-error" id="contact-email-error">{{ $message }}</p>
                @enderror
            </div>
        </div>

        <div class="form-field">
            <label for="contact-message">Message</label>
            <textarea id="contact-message" name="message" rows="6" maxlength="4000" required
                @error('message') aria-invalid="true" aria-describedby="contact-message-error" @enderror>{{ old('message') }}</textarea>
            @error('message')
                <p class="form-error" id="contact-message-error">{{ $message }}</p>
            @enderror
        </div>

        <button class="button" type="submit">Send message</button>
    </form>
</section>
