<?php

declare(strict_types=1);

namespace App\ObservationalMemory\Model;

/**
 * OM shared-model providers exposed in EasyAdmin.
 */
enum MemoryModelProvider: string
{
    case LlamaCpp = 'llama_cpp';
    case OpencodeGo = 'opencode-go';
    case Zai = 'zai';
    case Runpod = 'runpod';
    case Hyperinkling = 'hyperinkling';

    public function label(): string
    {
        return match ($this) {
            self::LlamaCpp => 'Local llama.cpp',
            self::OpencodeGo => 'OpenCode Go',
            self::Zai => 'Z.ai',
            self::Runpod => 'RunPod',
            self::Hyperinkling => 'Inkling (vLLM)',
        };
    }

    public function leavesHost(): bool
    {
        return match ($this) {
            self::LlamaCpp => false,
            self::OpencodeGo, self::Zai, self::Runpod, self::Hyperinkling => true,
        };
    }
}
