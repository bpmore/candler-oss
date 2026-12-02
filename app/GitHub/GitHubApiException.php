<?php
namespace App\GitHub;

/** Contains a status only, never an API body, token, or request URL. */
final class GitHubApiException extends \RuntimeException
{
    public function __construct(public readonly int $httpStatus)
    {
        parent::__construct('GitHub returned HTTP '.$httpStatus.'. Check the App installation and repository access. Existing inventory was kept.');
    }
}
