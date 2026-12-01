@extends('layouts.app')

@section('title', 'Account activity')

@section('content')
<div class="topbar">
    <div>
        <div class="eyebrow">Account security</div>
        <h1 class="page-title">Recent activity</h1>
        <p class="muted">A private history of important changes to your financial records and account security.</p>
    </div>
</div>

<div class="card">
    <p class="muted" style="font-size:12px;margin-top:0">For privacy, this history shows the type of record and the fields changed, not transaction amounts, descriptions, or private message contents.</p>
    @if ($events->isEmpty())
        <p class="muted">No account activity has been recorded yet.</p>
    @else
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>When</th>
                        <th>Action</th>
                        <th>Record</th>
                        <th>Fields affected</th>
                        <th>Actor</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($events as $event)
                        <tr>
                            <td>{{ $event->created_at->timezone(config('app.timezone'))->format('d M Y, H:i') }}</td>
                            <td>{{ str($event->action)->replace('_', ' ')->title() }}</td>
                            <td>{{ $event->subject_type }} #{{ $event->subject_id }}</td>
                            <td>{{ $event->changed_fields ? implode(', ', $event->changed_fields) : '—' }}</td>
                            <td>{{ $event->actor?->fullname ?? 'System / automated' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="pagination">{{ $events->links() }}</div>
    @endif
</div>
@endsection
