<?php

namespace Outspacers\HubReporter\Http;

use Illuminate\Http\Request;
use Outspacers\HubReporter\ReportBuilder;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** Answers the Hub's report request (protocol 1); `?packages=1` adds the package list. */
class ReportController
{
    public function __invoke(Request $request, ReportBuilder $builder): Response
    {
        try {
            $report = $builder->build($request->query('packages') === '1');

            return response()->json($report, 200, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (Throwable) {
            // An empty answer rather than an error page that could show configuration.
            return response('', 500, ['Cache-Control' => 'no-store']);
        }
    }
}
