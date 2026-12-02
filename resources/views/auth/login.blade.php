@extends('layouts.auth-layout')

{{-- ── SEO: this view is the site's public landing page (served at BOTH the
     root URL and /login), so it is the one auth screen that opts in to
     indexing. Every other auth page keeps the layout's noindex default. ── --}}
@section('title', 'Aquilala Irrigators Association Inc. — Sign In')
@section('description', 'Official member portal of the Aquilala Irrigators Association Inc. (Aqui lala) — sign in for crop, harvest, quotation and farm services in Barangay Aquino, Bulan, Sorsogon.')
@section('keywords', 'Aquilala, Aqui lala, Aquilala Irrigators, Aquilala Irrigators Association, Aquilala Bulan, Aquilala Sorsogon, Bulan Sorsogon farming services, irrigation association Philippines, Barangay Aquino Bulan Sorsogon, farmer member portal')
@section('robots', 'index, follow')
{{-- Self-referencing canonical. This same view is served at BOTH / and /login;
     pointing /login back at / made Lighthouse flag it as "canonical points to
     the domain's root URL, instead of an equivalent page of content". On the
     root URL url()->current() and url('/') both resolve through to('/'), so
     the landing page's canonical and og:url are byte-identical to before. --}}
@section('canonical', url()->current())

@section('form-content')
    @push('styles')
        <link rel="preconnect" href="https://fonts.googleapis.com">
        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
        {{-- Non-blocking: paint on the system font, swap to Urbanist when it loads. --}}
        <link href="https://fonts.googleapis.com/css2?family=Urbanist:ital,wght@0,100..900;1,100..900&display=swap" rel="stylesheet" media="print" onload="this.media='all'">
        <noscript><link href="https://fonts.googleapis.com/css2?family=Urbanist:ital,wght@0,100..900;1,100..900&display=swap" rel="stylesheet"></noscript>
    @endpush

    <style>
        /* Login page uses the Urbanist font (test only on this page) */
        .auth-container { font-family: 'Urbanist', ui-sans-serif, system-ui, sans-serif; }

        /* Make the brand logo slightly larger (login page only) */
        .form-brand-logo { width: 64px; height: 64px; }

        /* More breathing room below the Aquilala brand name (login page only) */
        .form-brand-sub { margin-top: 8px; }

        /* Consistent, breathable letter spacing across the whole login page */
        .auth-container .form-brand-name,
        .auth-container .form-brand-sub,
        .auth-container .visual-pane h2,
        .auth-container .visual-pane p { letter-spacing: 0.03em; }

        /* Log In button — matches the app's primary green */
        .login-btn { background: #4A7A54; color: #ffffff; box-shadow: 0 4px 12px rgba(22, 163, 74, 0.25); }
        .login-btn:hover { background: #15803d; transform: translateY(-1px); box-shadow: 0 6px 16px rgba(22, 163, 74, 0.3); }

        /* Letter-spacing on typed input text */
        #loginForm input:not([type="hidden"]) { letter-spacing: 0.05em; color: #4a554d; }

        /* Keep autofilled text from turning dark/black */
        #loginForm input:-webkit-autofill,
        #loginForm input:-webkit-autofill:hover,
        #loginForm input:-webkit-autofill:focus,
        #loginForm input:-webkit-autofill:active {
            -webkit-text-fill-color: #4a554d;
            -webkit-box-shadow: 0 0 0 1000px #fafbfa inset;
            transition: background-color 5000s ease-in-out 0s;
        }

    </style>

    <h1 style="margin: 0 0 6px 0; font-size: 24px; font-weight: 700; color: #232f27; letter-spacing: 0.03em;">Welcome back</h1>
    <p style="margin: 0 0 24px 0; color: #606d64; font-size: 14px; letter-spacing: 0.03em;">Sign in to access your dashboard.</p>

    @if ($errors->any())
        <div style="background: #fdf2f2; color: #9b2c2c; border: 1px solid #fde8e8; padding: 14px; border-radius: 8px; margin-bottom: 20px; font-size: 14px;">
            <ul style="margin: 0; padding-left: 20px; line-height: 1.5;">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <form method="POST" action="{{ route('login.post') }}" id="loginForm" novalidate>
        @csrf

        {{-- Email credential --}}
        <div id="email-group" style="margin-bottom: 16px;">
            <label for="login-email" style="display: block; font-size: 13px; font-weight: 600; margin-bottom: 6px; color: #3d4a41; letter-spacing: 0.05em;">
                Email Address <span style="color: #e87070; font-size: 24px; font-weight: 400; font-family: Georgia, 'Times New Roman', serif; position: relative; top: -7px; vertical-align: middle; line-height: 1;">∗</span>
            </label>
            <input type="email" id="login-email" name="email" value="{{ old('email') }}" required placeholder="name@gmail.com"
                   autocomplete="email" aria-required="true"
                   style="width: 100%; padding: 11px 14px; border: 1px solid #e2e8f0; border-radius: 8px; box-sizing: border-box; font-size: 15px; background: #fafbfa; transition: border-color 0.2s, box-shadow 0.2s; outline: none;" />
            <div id="login-email-feedback" style="font-size: 12px; margin-top: 4px; min-height: 18px; transition: color 0.2s;"></div>
        </div>

        <div style="margin-bottom: 24px;">
            <label for="login-password" style="display: block; font-size: 13px; font-weight: 600; margin-bottom: 6px; color: #3d4a41; letter-spacing: 0.05em;">
                Password <span style="color: #e87070; font-size: 24px; font-weight: 400; font-family: Georgia, 'Times New Roman', serif; position: relative; top: -7px; vertical-align: middle; line-height: 1;">∗</span>
            </label>
            <div style="position: relative;">
                <input type="password" id="login-password" name="password" required placeholder="••••••••"
                       minlength="8" aria-required="true"
                       style="width: 100%; padding: 11px 44px 11px 14px; border: 1px solid #e2e8f0; border-radius: 8px; box-sizing: border-box; font-size: 15px; background: #fafbfa; transition: border-color 0.2s, box-shadow 0.2s; outline: none;" />
                
                <button type="button" onclick="togglePasswordVisibility()" aria-label="Show password" aria-controls="login-password" aria-pressed="false" style="position: absolute; right: 12px; top: 50%; transform: translateY(-50%); background: none; border: none; cursor: pointer; padding: 4px; display: flex; align-items: center; justify-content: center; color: #606d64;">
                    <svg id="eye-icon" xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path id="eye-open" d="M2.062 12.348a1 1 0 0 1 0-.696 10.75 10.75 0 0 1 19.876 0 1 1 0 0 1 0 .696 10.75 10.75 0 0 1-19.876 0z"></path>
                        <circle id="eye-pupil" cx="12" cy="12" r="3"></circle>
                        <line id="eye-slash" x1="3" y1="3" x2="21" y2="21" stroke="currentColor" stroke-width="2" style="display: none;"></line>
                    </svg>
                </button>
            </div>
            <div id="login-password-feedback" style="font-size: 12px; margin-top: 4px; min-height: 18px; transition: color 0.2s;"></div>
        </div>

        <div style="text-align: right; margin: -14px 0 18px 0;">
            <a href="{{ route('password.request') }}" style="color: #436149; font-size: 13px; font-weight: 600; letter-spacing: 0.03em; text-decoration: none;">
                Forgot password?
            </a>
        </div>

        <button type="submit" class="login-btn" style="width: 100%; border: none; padding: 12px 14px; border-radius: 8px; font-size: 15px; font-weight: 600; letter-spacing: 0.08em; cursor: pointer; transition: background 0.2s, transform 0.2s, box-shadow 0.2s;">
            Log In
        </button>

        <div style="margin: 24px 0 0 0; text-align: center; font-family: sans-serif;">
            <p style="margin: 0; color: #606d64; font-size: 12px; font-weight: 500; letter-spacing: 0.03em; text-wrap: balance;">
                Need access? Contact the Aquilala administrator.
            </p>
            <p style="margin: 6px 0 0 0; color: #6b7770; font-size: 12px; letter-spacing: 0.03em; text-wrap: balance;">
                Visit the IA Office, Barangay Aquino, Bulan, Sorsogon.
            </p>
        </div>

    </form>
@endsection

@section('scripts')
<script>
    function togglePasswordVisibility() {
        const passwordInput = document.getElementById('login-password');
        const eyeSlash = document.getElementById('eye-slash');
        const eyePupil = document.getElementById('eye-pupil');
        const toggle = document.querySelector('button[aria-controls="login-password"]');

        if (passwordInput.type === 'password') {
            passwordInput.type = 'text';
            eyeSlash.style.display = 'block';
            eyePupil.style.display = 'none';
            if (toggle) { toggle.setAttribute('aria-label', 'Hide password'); toggle.setAttribute('aria-pressed', 'true'); }
        } else {
            passwordInput.type = 'password';
            eyeSlash.style.display = 'none';
            eyePupil.style.display = 'block';
            if (toggle) { toggle.setAttribute('aria-label', 'Show password'); toggle.setAttribute('aria-pressed', 'false'); }
        }
    }

    // ── Inline validation helpers ──
    function setFieldState(inputEl, feedbackEl, isValid, message) {
        if (isValid) {
            inputEl.style.border = '1px solid #4A7A54';
            inputEl.style.boxShadow = 'none';
            feedbackEl.style.color = '#4A7A54';
            feedbackEl.textContent = message || '✓ Valid';
        } else {
            inputEl.style.border = '1px solid #e87070';
            inputEl.style.boxShadow = 'none';
            feedbackEl.style.color = '#d05b5b';
            feedbackEl.textContent = message || 'Required';
        }
    }

    // ── Login Email validation ──
    document.getElementById('login-email').addEventListener('blur', function () {
        const val = this.value.trim();
        const fb = document.getElementById('login-email-feedback');
        if (val.length === 0) {
            setFieldState(this, fb, false, 'Email address is required.');
        } else if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(val)) {
            setFieldState(this, fb, false, 'Please enter a valid email address.');
        } else {
            setFieldState(this, fb, true, '✓ Valid email format');
        }
    });

    // ── Login Password validation ──
    document.getElementById('login-password').addEventListener('blur', function () {
        const val = this.value;
        const fb = document.getElementById('login-password-feedback');
        if (val.length === 0) {
            setFieldState(this, fb, false, 'Password is required.');
        } else if (val.length < 8) {
            setFieldState(this, fb, false, 'Password must be at least 8 characters.');
        } else {
            setFieldState(this, fb, true, '✓ Password meets requirements');
        }
    });

    // ── Clear red state on focus for all fields ──
    document.querySelectorAll('input').forEach(input => {
        input.addEventListener('focus', function () {
            const fieldId = this.getAttribute('id');
            const fb = fieldId ? document.getElementById(fieldId + '-feedback') : null;
            if (fb) fb.textContent = '';

            if (fb) {
                this.style.border = '1px solid #7fae8b';
                this.style.boxShadow = 'none';
            }
        });
    });
</script>
@endsection
