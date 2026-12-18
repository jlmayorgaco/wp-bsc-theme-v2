<?php
declare(strict_types=1);
require __DIR__ . '/OUT02.php';
$src = dirname( __DIR__, 2 ) . '/src/';
foreach ( array( 'Ports/RestockStore.php', 'Ports/Catalog.php', 'Domain/Sales/Money.php', 'Domain/Sales/ProductOffer.php', 'Application/Outreach/WatchVariant.php', 'Application/Outreach/NotifyRestock.php' ) as $file ) {
	require_once $src . $file;
}
final class RestockMemory implements \BSC\Chat\Ports\RestockStore {
	public array $rows = array();
	public function transaction( callable $run ): mixed { return $run(); }
	public function find( array $scope, string $id ): ?array { return $this->rows[json_encode($scope) . $id] ?? null; }
	public function save( array $scope, array $watch ): void { $this->rows[json_encode($scope) . $watch['id']] = $watch; }
}
final class RestockCatalog implements \BSC\Chat\Ports\Catalog {
	public bool $available = true;
	public function find( int $product_id, ?int $variation_id = null, ?string $variant_key = null ): ?\BSC\Chat\Domain\Sales\ProductOffer {
		return new \BSC\Chat\Domain\Sales\ProductOffer($product_id, $variation_id, $variant_key, 'bodega', $this->available, new \BSC\Chat\Domain\Sales\Money(100,'COP'), '50 ml', 'https://example.com/product');
	}
}
$memory = new RestockMemory();
$catalog = new RestockCatalog();
$clock = new OutreachTestClock();
$watch = new \BSC\Chat\Application\Outreach\WatchVariant($memory,$clock,fn($s,$r,$e) => 'verified' === $e);
$id = '66666666-6666-6666-6666-666666666666';
$request = array('id'=>$id,'identity_id'=>$id,'thread_id'=>$job['thread_id'],'product_id'=>10,'variant_key'=>'50ml','stock_source'=>'bodega','expires_at'=>$clock->now()->getTimestamp()+3600);
$watch->handle($scope,$request,'verified');
$notify = new \BSC\Chat\Application\Outreach\NotifyRestock($memory,$catalog,$clock,$schedule,fn()=>true);
$notify->inventory_changed($scope,$id);
$notify->inventory_changed($scope,$id);
$catalog->available = false;
outreach_expect(null === $notify->before_send($scope,$id));
$catalog->available = true;
outreach_expect(null !== $notify->before_send($scope,$id));
outreach_expect(null === $notify->before_send($scope,$id));
$notify->close($scope,$id,'withdrawal');
outreach_expect(null === $notify->before_send($scope,$id));
echo "OUT05 OK\n";
