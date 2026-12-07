@extends('campaigns::layout')

@section('title', __('campaigns::pages.authorize.title', ['client' => $client]))

@section('content')
    <h1>
        {{ __('campaigns::pages.authorize.heading', ['client' => $client, 'app' => $app]) }}
    </h1>

    <p>
        {{ __($full ? 'campaigns::pages.authorize.full' : 'campaigns::pages.authorize.read', ['account' => $account]) }}
    </p>

    <p class="address">
        {{ __('campaigns::pages.authorize.returns', ['host' => $returns]) }}
        @if ($document !== null)
            {{ __('campaigns::pages.authorize.document', ['host' => $document]) }}
        @endif
    </p>

    @if ($loopback)
        <p class="note">
            {{ __('campaigns::pages.authorize.loopback') }}
        </p>
    @endif

    <form method="POST" action="{{ $action }}">
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
        <input type="hidden" name="approval" value="{{ $approval }}">
        <button type="submit" name="decision" value="approve">
            {{ __('campaigns::pages.authorize.approve') }}
        </button>
        <button type="submit" name="decision" value="deny" class="secondary">
            {{ __('campaigns::pages.authorize.deny') }}
        </button>
    </form>
@endsection
