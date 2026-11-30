<?php

use Kanboard\Model\ProjectPermissionModel;
use Kanboard\Plugin\Notifications\Model\SubscriptionModel;
use PHPUnit\Framework\TestCase;
use Pimple\Container;

final class SubscriptionModelTest extends TestCase
{
    public function testAnonymousUserIsNotAllowed(): void
    {
        $model = new SubscriptionModel(new Container());

        self::assertFalse($model->allows(1, 0));
    }

    public function testOnlyProjectMembersAreAllowed(): void
    {
        $permissions = $this->createStub(ProjectPermissionModel::class);
        $permissions->method('isMember')->willReturnMap([
            [1, 2, true],
            [1, 3, false],
        ]);
        $model = new SubscriptionModel(new Container(['projectPermissionModel' => $permissions]));

        self::assertTrue($model->allows(1, 2));
        self::assertFalse($model->allows(1, 3));
    }
}
