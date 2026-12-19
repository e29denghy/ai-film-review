<?php

namespace App\Http\Controllers;

use App\Models\Version;
use App\Review\Report;
use Illuminate\Http\Request;

class ReportController
{
    public function __invoke(Request $request, Version $version)
    {
        $format = $request->query('format', 'html');
        abort_unless(in_array($format, ['html', 'md'], true), 422);
        $report = new Report($version);

        return response($report->render($format), 200, [
            'Content-Type' => ($format === 'html' ? 'text/html' : 'text/markdown').'; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="review-'.$version->id.'.'.$format.'"',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; sandbox",
        ]);
    }
}
