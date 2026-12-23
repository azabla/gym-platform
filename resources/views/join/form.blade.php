@extends('join.layout')

@section('title', __('join.title', ['gym' => $gym->name]))

@section('content')
    @if (session('signed_up'))
        <h1>{{ __('join.thanks_title') }}</h1>
        <p role="status">{{ __('join.thanks', ['gym' => $gym->name]) }}</p>
    @else
        <h1>{{ __('join.title', ['gym' => $gym->name]) }}</h1>
        <p>{{ __('join.intro', ['gym' => $gym->name]) }}</p>

        @if ($invited)
            <p class="invited">
                {{ __('join.invited', ['gym' => $gym->name]) }}
                @if ($welcome !== null)
                    {{ __('join.welcome', ['discount' => $welcome]) }}
                @endif
            </p>
        @endif

        @error('form')
            <p class="form-error" role="alert">{{ $message }}</p>
        @enderror

        <form method="POST" action="{{ route('join.store', $gym) }}">
            @csrf
            <input type="hidden" name="lang" value="{{ $language->value }}">

            <label for="full_name">{{ __('join.full_name') }}</label>
            <input id="full_name" name="full_name" type="text" autocomplete="name" maxlength="120" value="{{ old('full_name') }}" required>
            @error('full_name')
                <div class="error">{{ $message }}</div>
            @enderror

            <label for="phone">{{ __('join.phone') }}</label>
            <input id="phone" name="phone" type="tel" autocomplete="tel" placeholder="0911 234 567" value="{{ old('phone') }}" required>
            @error('phone')
                <div class="error">{{ $message }}</div>
            @enderror

            @if ($branches->count() > 1)
                <label for="branch_id">{{ __('join.branch') }}</label>
                <select id="branch_id" name="branch_id">
                    <option value="">{{ __('join.any_branch') }}</option>
                    @foreach ($branches as $branch)
                        <option value="{{ $branch->id }}" @selected((string) old('branch_id') === (string) $branch->id)>{{ $branch->name }}</option>
                    @endforeach
                </select>
                @error('branch_id')
                    <div class="error">{{ $message }}</div>
                @enderror
            @endif

            <label for="interest">{{ __('join.interest') }} <small>({{ __('join.optional') }})</small></label>
            <textarea id="interest" name="interest" rows="3" maxlength="500" placeholder="{{ __('join.interest_example') }}">{{ old('interest') }}</textarea>
            @error('interest')
                <div class="error">{{ $message }}</div>
            @enderror

            @if ($asksForACode)
                <label for="ref">{{ __('join.invite_code') }} <small>({{ __('join.optional') }})</small></label>
                <input id="ref" name="ref" type="text" autocomplete="off" autocapitalize="characters" maxlength="20" value="{{ $inviteCode }}">
            @elseif ($inviteCode !== '')
                <input type="hidden" name="ref" value="{{ $inviteCode }}">
            @endif

            <div class="website" aria-hidden="true">
                <label for="website">Website</label>
                <input id="website" name="website" type="text" tabindex="-1" autocomplete="off">
            </div>

            <label class="agree">
                <input name="agree" type="checkbox" value="1" @checked(old('agree')) required>
                <span>{{ __('join.agree', ['gym' => $gym->name]) }}</span>
            </label>
            @error('agree')
                <div class="error">{{ $message }}</div>
            @enderror

            <button type="submit">{{ __('join.send') }}</button>
        </form>
    @endif
@endsection
