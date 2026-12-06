<?php

namespace App\Imports;

use App\Models\TempMailAddress;
use App\Services\EmailVerifier;
use Illuminate\Database\Eloquent\Model;
use Maatwebsite\Excel\Concerns\ToModel;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

class ImportData implements ToModel, WithHeadingRow
{
    protected ?int $userId;

    protected EmailVerifier $verifier;

    public function __construct(?int $userId = null, ?EmailVerifier $verifier = null)
    {
        $this->userId = $userId ?? (auth()->check() ? auth()->id() : null);
        $this->verifier = $verifier ?? app(EmailVerifier::class);
    }

    /**
     * @return Model|null
     */
    public function model(array $row): Model|array|null
    {
        // Map column names to database fields - support both new and old formats
        $emailField = strtolower(trim((string) ($row['email_address'] ?? $row['email'] ?? '')));
        $firstNameField = $row['given_name'] ?? $row['first_name'] ?? null;
        $lastNameField = $row['family_name'] ?? $row['last_name'] ?? null;
        $phoneField = $row['phone'] ?? null;
        $companyField = $row['company'] ?? null;
        $notesField = $row['notes'] ?? null;

        // Skip rows without valid RFC syntax
        if ($emailField === '' || ! $this->verifier->hasValidSyntax($emailField)) {
            return null;
        }

        return new TempMailAddress([
            'user_id' => $this->userId,
            'email' => $emailField,
            'first_name' => $firstNameField,
            'last_name' => $lastNameField,
            'phone' => $phoneField,
            'company' => $companyField,
            'notes' => $notesField,
        ]);
    }
}
