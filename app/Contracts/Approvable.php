<?php

namespace App\Contracts;

use App\Models\User;

/** Objek yang dapat diajukan melalui approval workflow. */
interface Approvable
{
    public function workflowType(): string;

    public function workflowAmount(): ?float;

    public function workflowLabel(): string;

    /** @param 'submitted'|'approved'|'revision'|'rejected' $outcome */
    public function applyWorkflowOutcome(string $outcome, User $actor): void;
}
