<?php

namespace App\Enums;

enum QrisStatus: string
{
    case Accepted = 'accepted';
    case Rejected = 'rejected';
    case ProofSubmitted = 'proof_submitted';

    public function label(): string
    {
        return match ($this) {
            self::Accepted => 'Diterima',
            self::Rejected => 'Ditolak',
            self::ProofSubmitted => 'Bukti Terkirim',
        };
    }
}
