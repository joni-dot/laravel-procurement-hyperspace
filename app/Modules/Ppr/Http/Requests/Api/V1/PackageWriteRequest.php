<?php

namespace App\Modules\Ppr\Http\Requests\Api\V1;

use App\Http\Requests\Api\JsonWriteRequest;
use App\Modules\Ppr\Api\FindsPickedProjects;
use App\Modules\Ppr\Models\Package;
use App\Modules\Ppr\Models\Project;
use LogicException;

/**
 * A change to a package of a project picked for the API client. The project and the package are looked up before
 * the fields are checked, so a client can't tell from a message about a field whether one it may not reach exists.
 */
abstract class PackageWriteRequest extends JsonWriteRequest
{
    use FindsPickedProjects;

    private ?Project $project = null;

    private ?Package $package = null;

    public function project(): Project
    {
        return $this->project ?? throw new LogicException('The project is looked up before the fields are checked.');
    }

    public function package(): Package
    {
        return $this->package ?? throw new LogicException('The package is looked up before the fields are checked.');
    }

    protected function prepareForValidation(): void
    {
        $this->project = $this->pickedProject($this, (int) $this->route('project'));

        if ($this->route('package') !== null) {
            $this->package = $this->project->packages()->findOrFail((int) $this->route('package'));
        }

        $this->findNamedRecord();

        parent::prepareForValidation();
    }

    /**
     * For a request whose address names one more record: looked up here, before the body is read, so a malformed body
     * gets the same "not found" as any other.
     */
    protected function findNamedRecord(): void {}

    /** Null only when the rules are read without a request, to list the fields. */
    protected function projectIfKnown(): ?Project
    {
        return $this->project;
    }

    protected function packageIfKnown(): ?Package
    {
        return $this->package;
    }
}
