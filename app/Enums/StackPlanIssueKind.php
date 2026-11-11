<?php

namespace App\Enums;

enum StackPlanIssueKind: string
{
    case UndeclaredVolume = 'undeclared_volume';
    case ExternalVolume = 'external_volume';
    case MissingDump = 'missing_dump';
    case CredentialDerivation = 'credential_derivation';
    case AmbiguousExcludedSource = 'ambiguous_excluded_source';

    public function label(): string
    {
        return match ($this) {
            self::UndeclaredVolume => 'Undeclared Volume',
            self::ExternalVolume => 'External Volume',
            self::MissingDump => 'Missing Dump',
            self::CredentialDerivation => 'Credential Derivation',
            self::AmbiguousExcludedSource => 'Ambiguous Excluded Source',
        };
    }
}
