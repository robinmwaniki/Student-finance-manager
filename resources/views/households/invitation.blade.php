@extends('layouts.app')
@section('title', 'Accept household invitation')
@section('content')
<div class="card" style="max-width:620px;margin:40px auto">
    <div class="eyebrow">Household invitation</div>
    <h1 class="page-title" style="margin-bottom:12px">Join {{ $invitation->household->name }}</h1>
    <p class="muted">You are invited as a {{ $invitation->role }} using {{ $invitation->email }}.</p>
    <p>Your personal transactions, wallets, savings, debts and journals remain private. Only shared budget contributions you explicitly enter will be visible to household members.</p>
    <form method="POST" action="{{ route('households.invitations.accept', [$invitation, $token]) }}">
        @csrf
        <button class="btn" type="submit">Accept invitation</button>
        <a class="btn btn-light" href="{{ route('households.index') }}">Cancel</a>
    </form>
</div>
@endsection
