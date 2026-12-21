<?php

declare(strict_types=1);

use Rector\CodeQuality\Rector\Isset_\IssetOnPropertyObjectToPropertyExistsRector;
use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\For_\RemoveDeadIfForeachForRector;
use Rector\DeadCode\Rector\For_\RemoveDeadLoopRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveEmptyClassMethodRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveMixedDocblockOverruledByNativeTypeRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveReturnTagIncompatibleWithNativeTypeRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPrivateMethodParameterRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPrivateMethodRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUselessParamTagRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUselessReturnTagRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUselessUnionReturnDocblockRector;
use Rector\DeadCode\Rector\Property\RemoveUselessVarTagRector;
use Rector\Php70\Rector\StmtsAwareInterface\IfIssetToCoalescingRector;
use Rector\Php81\Rector\Array_\ArrayToFirstClassCallableRector;
use Rector\Php80\Rector\Class_\ClassPropertyAssignToConstructorPromotionRector;
use Rector\Php81\Rector\Property\ReadOnlyPropertyRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnNeverTypeRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnTypeFromStrictFluentReturnRector;
use Rector\TypeDeclaration\Rector\FuncCall\AddArrayFunctionClosureParamTypeRector;
use Rector\TypeDeclaration\Rector\FunctionLike\AddClosureParamTypeForArrayMapRector;
use Rector\TypeDeclaration\Rector\FunctionLike\AddClosureParamTypeForArrayReduceRector;
use Rector\TypeDeclaration\Rector\StmtsAwareInterface\SafeDeclareStrictTypesRector;

return RectorConfig::configure()
    ->withPaths([
        __DIR__ . '/src',
        __DIR__ . '/tests',
    ])
    ->withSkip([
        ReadOnlyPropertyRector::class,
        ClassPropertyAssignToConstructorPromotionRector::class,
        AddClosureParamTypeForArrayMapRector::class,
        AddClosureParamTypeForArrayReduceRector::class,
        AddArrayFunctionClosureParamTypeRector::class,
        RemoveDeadLoopRector::class,
        RemoveDeadIfForeachForRector::class,
        RemoveUselessReturnTagRector::class,
        RemoveUselessParamTagRector::class,
        RemoveUselessVarTagRector::class,
        RemoveUselessUnionReturnDocblockRector::class,
        RemoveMixedDocblockOverruledByNativeTypeRector::class,
        RemoveReturnTagIncompatibleWithNativeTypeRector::class,
        ReturnTypeFromStrictFluentReturnRector::class,
        ReturnNeverTypeRector::class,
        SafeDeclareStrictTypesRector::class,
        IssetOnPropertyObjectToPropertyExistsRector::class,
        IfIssetToCoalescingRector::class,
        // ArrayFormProcessorListener and SyncDispatchTest pin Cake's
        // array-callable handler form; converting it to a first-class
        // callable would hide the regression.
        ArrayToFirstClassCallableRector::class => [
            __DIR__ . '/tests/TestCase/Sync/ArrayFormProcessorListener.php',
            __DIR__ . '/tests/TestCase/Sync/SyncDispatchTest.php',
        ],
        // PrivateMethodJob's private execute() is never called directly:
        // it exists so string targets naming it are non-executable.
        RemoveUnusedPrivateMethodRector::class => [
            __DIR__ . '/tests/TestCase/Bus/Fixtures/PrivateMethodJob.php',
        ],
        RemoveUnusedPrivateMethodParameterRector::class => [
            __DIR__ . '/tests/TestCase/Bus/Fixtures/PrivateMethodJob.php',
        ],
        // SyncDispatchTest listener doubles reference empty record()
        // methods by string name from implementedEvents().
        RemoveEmptyClassMethodRector::class => [
            __DIR__ . '/tests/TestCase/Sync/SyncDispatchTest.php',
        ],
    ])
    ->withPreparedSets(
        deadCode: true,
        codeQuality: true,
        codingStyle: true,
        typeDeclarations: true,
    )
    ->withPhpSets(php83: true);
