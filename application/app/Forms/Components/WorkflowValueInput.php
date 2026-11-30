<?php

namespace App\Forms\Components;

use Closure;
use Filament\Forms\Components\TextInput;

/** A single stored value, with either a known option or a workflow expression. */
class WorkflowValueInput extends TextInput
{
    protected string $view = 'forms.components.workflow-value-input';

    protected function setUp(): void
    {
        parent::setUp();

        // Workflow values retain JSON types; explicit rules added by the caller still apply.
        $this->rules = array_values(array_filter($this->rules, static fn (array $rule): bool => $rule[0] !== 'string'));
    }

    protected array|Closure $valueOptions = [];
    protected bool|Closure $hasValueOptions = false;
    protected bool $multipleValues = false;

    public function multiple(bool $condition = true): static { $this->multipleValues = $condition; return $this; }
    public function isMultiple(): bool { return $this->multipleValues; }

    public function hasValueOptions(): bool { return (bool) $this->evaluate($this->hasValueOptions); }
    protected int $textareaRows = 0;
    protected array|Closure $valueSuggestions = [];
    protected bool $relativePath = false;
    protected bool $collectionPath = false;

    public function relativePath(): static { $this->relativePath = true; return $this; }
    public function isRelativePath(): bool { return $this->relativePath; }
    public function collectionPath(): static { $this->collectionPath = true; return $this; }
    public function isCollectionPath(): bool { return $this->collectionPath; }

    public function suggestions(array|Closure $options): static { $this->valueSuggestions = $options; return $this; }
    public function getValueSuggestions(): array { return $this->evaluate($this->valueSuggestions); }

    public function multiline(int $rows = 4): static { $this->textareaRows = $rows; return $this; }
    public function getTextareaRows(): int { return $this->textareaRows; }

    public function options(array|Closure $options, bool|Closure $condition = true): static
    {
        $this->valueOptions = $options;
        $this->hasValueOptions = $condition;
        return $this;
    }

    public function getValueOptions(): array
    {
        return $this->evaluate($this->valueOptions);
    }
}
