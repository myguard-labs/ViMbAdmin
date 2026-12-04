<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use ViMbAdmin\Kernel\Doctrine\EntityManagerFactory;

EntityManagerFactory::registerEntityAutoloaders(['resources' => ['doctrine2' => [
    'models_path' => __DIR__ . '/../application',
    'repositories_path' => __DIR__ . '/../application',
]]]);
$config = ORMSetup::createAttributeMetadataConfiguration([__DIR__ . '/../application/Entities'], true);
if (PHP_VERSION_ID >= 80400) {
    $config->enableNativeLazyObjects(true);
}
$em = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_mysql', 'serverVersion' => '8.0'], $config), $config);
$checks = 0;
$check = static function (string $label, bool $ok) use (&$checks): void {
    $checks++;
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $label);
    }
};
$metadata = $em->getClassMetadata(\Entities\Domain::class);
$check('every ORM domain update uses optimistic capacity versioning', $metadata->isVersioned && $metadata->versionField === 'capacity_version');
foreach (['Alias', 'Mailbox'] as $kind) {
    $domain = new \Entities\Domain();
    $set = 'set' . $kind . 'Count';
    $get = 'get' . $kind . 'Count';
    $increase = 'increase' . $kind . 'Count';
    $decrease = 'decrease' . $kind . 'Count';
    $domain->$set(1);
    $original = $domain->getModified();
    $domain->$set(1);
    $check($kind . ': assigning the same count is a no-op', $domain->getModified() === $original);
    $domain->$increase();
    $check($kind . ': increment changes count and ORM dirty marker', $domain->$get() === 2 && $domain->getModified() !== $original);
    $domain->$decrease();
    $check($kind . ': net-zero increment/decrement remains dirty', $domain->$get() === 1 && $domain->getModified() !== $original);
    $original = $domain->getModified();
    $domain->$set(0);
    $check($kind . ': setter writer changes count and ORM dirty marker', $domain->$get() === 0 && $domain->getModified() !== $original);
    $original = $domain->getModified();
    $domain->$decrease();
    $check($kind . ': zero cannot underflow or create a phantom update', $domain->$get() === 0 && $domain->getModified() === $original);
    try {
        (new ReflectionMethod($domain, $set))->invoke($domain, ['malformed']);
        $check($kind . ': malformed count rejected', false);
    } catch (TypeError) {
        $check($kind . ': malformed count has no mutation side effects', $domain->$get() === 0 && $domain->getModified() === $original);
    }
}
// Match a hydrated snapshot and a new PHP timestamp in the same SQL second.
// A test that reads the wall clock twice could pass at a second boundary.
$original = new DateTime('2026-01-01 01:02:03.000000');
$sameSecond = new DateTime('2026-01-01 01:02:03.456789');
$type = Type::getType(Types::DATETIME_MUTABLE);
$platform = $em->getConnection()->getDatabasePlatform();
$check('the distinct timestamps bind the same DATETIME value', $original != $sameSecond
    && $type->convertToDatabaseValue($original, $platform) === $type->convertToDatabaseValue($sameSecond, $platform));
$uow = $em->getUnitOfWork();
foreach (['Alias' => 'alias_count', 'Mailbox' => 'mailbox_count'] as $kind => $field) {
    $domain = (new \Entities\Domain())->setDomain('capacity.test')->setModified($original);
    (new ReflectionProperty($domain, 'id'))->setValue($domain, 1);
    (new ReflectionProperty($domain, $field))->setValue($domain, 0);
    $uow->registerManaged($domain, ['id' => 1], [
        'domain' => 'capacity.test', $field => 0, 'modified' => $original, 'capacity_version' => 1,
    ]);
    $set = 'set' . $kind . 'Count';
    $increase = 'increase' . $kind . 'Count';
    $decrease = 'decrease' . $kind . 'Count';
    $domain->$set(0);
    $domain->$decrease();
    $uow->computeChangeSets();
    $check($kind . ': no-op and underflow schedule no ORM UPDATE', !$uow->isScheduledForUpdate($domain)
        && $uow->getEntityChangeSet($domain) === []);

    $domain->$increase();
    $domain->$decrease();
    $domain->setModified($sameSecond);
    $uow->computeChangeSets();
    $check($kind . ': same-second net-zero transition schedules a versioned ORM UPDATE', $uow->isScheduledForUpdate($domain)
        && $uow->getEntityChangeSet($domain) === ['modified' => [$original, $sameSecond]]);
    $em->clear();
}
echo 'ALL PASSED (' . $checks . " checks)\n";
