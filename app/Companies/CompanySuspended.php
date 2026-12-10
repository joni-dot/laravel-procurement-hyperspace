<?php

namespace App\Companies;

use App\Http\Responses\ErrorAnswers;
use App\Models\Company;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A member opened a suspended company (EnterCompany). The company stays closed: the page that says so is drawn
 * with the shared data of the person's account, like an account page, never with the company's. Not an error
 * to report, and not a refusal for the security log: the person is a member and is told the truth.
 */
final class CompanySuspended extends RuntimeException implements ShouldntReport
{
    public function __construct(public readonly Company $company)
    {
        parent::__construct('The company is suspended.');
    }

    public function render(Request $request): Response
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => __('This company is suspended.')], Response::HTTP_FORBIDDEN);
        }

        return app(ErrorAnswers::class)->page($this, $request, Response::HTTP_FORBIDDEN, 'companies/Suspended', [
            'companyName' => $this->company->name,
        ]);
    }
}
