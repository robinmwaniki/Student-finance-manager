<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\View\View;

class AuditEventController extends Controller
{
    public function index(Request $request): View
    {
        return view('finance.activity.index', [
            'events' => $request->user()
                ->auditEvents()
                ->with('actor:id,fullname')
                ->latest('created_at')
                ->paginate(25),
        ]);
    }
}
