<?php

namespace App\Http\Controllers;

use Illuminate\View\View;

class HelpController extends Controller
{
    /**
     * Display the help page.
     *
     * @return View
     */
    public function index()
    {
        return view('sakip.help.index');
    }
}
