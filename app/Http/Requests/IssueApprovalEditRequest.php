<?php

namespace App\Http\Requests;

/**
 * `POST …/issues/{ticketIssue}/approvals/{approval}/edit`: the decision as it
 * should have been recorded (same body as recording one, without files).
 */
class IssueApprovalEditRequest extends IssueApprovalStoreRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = parent::rules();
        unset($rules['files'], $rules['files.*']);

        return $rules;
    }
}
