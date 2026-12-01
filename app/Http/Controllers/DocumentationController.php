<?php

namespace App\Http\Controllers;

use Illuminate\View\View;

class DocumentationController extends Controller
{
    /**
     * Display the documentation page.
     *
     * @return View
     */
    public function index()
    {
        return view('sakip.documentation.index');
    }
}
