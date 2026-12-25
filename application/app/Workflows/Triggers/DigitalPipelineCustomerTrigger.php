<?php

namespace App\Workflows\Triggers;

final class DigitalPipelineCustomerTrigger extends DigitalPipelineTrigger
{
    public static function type(): string { return 'digital-pipeline-customer'; }
    public static function name(): string { return 'Digital Pipeline: покупатели'; }
    public static function description(): string { return 'Выберите этот поток в действии виджета на этапе воронки покупателей amoCRM.'; }
}
