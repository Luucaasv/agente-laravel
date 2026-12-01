<?php

namespace Tests\Unit;

use App\Support\SystemPrompt;
use PHPUnit\Framework\TestCase;

class SystemPromptTest extends TestCase
{
    public function test_blank_template_lines_are_dropped(): void
    {
        $cases = [
            "Who you are: a chef\nPersonality: \nNever: swear" => "Who you are: a chef\nNever: swear",
            "Where I live: \nLanguage: \nOther: " => '',
            "Hobbies:\n- games\n- guitar\nThings to avoid: " => "Hobbies:\n- games\n- guitar",
            'Plain text with no labels.' => 'Plain text with no labels.',
            "Note: 10:30 is fine\nAlways: " => 'Note: 10:30 is fine',
            "Time:\n10:30 meeting" => "Time:\n10:30 meeting",
            "Ação: \nIdioma: português" => 'Idioma: português',
        ];

        foreach ($cases as $given => $expected) {
            $this->assertSame($expected, SystemPrompt::dropEmptyTemplateLines($given), "Input: {$given}");
        }
    }
}
