<?php

declare(strict_types=1);

// Rows read and written as JSON, as an API's list is: php -d opcache.jit=0 benchmarks/json.php

require dirname(__DIR__) . '/vendor/autoload.php';

use Crab\Database\Database;
use Crab\Tide\Model;
use Crab\Tide\Table;
use Crab\Tide\Tide;

#[Table('products')]
final class BenchProduct extends Model
{
    public int $id;
    public string $sku;
    public string $name;
    public string $category;
    public int $price;
    public int $stock;
    public ?\DateTimeImmutable $created_at;
    public ?\DateTimeImmutable $updated_at;
    public ?string $details = null;
}

final readonly class ProductView
{
    public function __construct(
        public int $id,
        public string $sku,
        public string $name,
        public string $category,
        public int $price,
        public int $stock,
    ) {}
}

$db = new Database(static fn(): PDO => new PDO('sqlite::memory:'));
Tide::use($db);
$db->execute('create table products (id integer primary key, sku text, name text, category text, price integer, stock integer, created_at text, updated_at text, details text)');
for ($id = 1; $id <= 100; ++$id) {
    $db->table('products')->insert([
        'id' => $id,
        'sku' => "KIT-{$id}",
        'name' => 'Stoneware Mug',
        'category' => 'kitchen',
        'price' => 1400,
        'stock' => 7,
        'created_at' => '2026-01-02 03:04:05',
        'updated_at' => '2026-01-02 03:04:05',
        'details' => '{"colour":"blue"}',
    ]);
}

$columns = ['id', 'sku', 'name', 'category', 'price', 'stock'];
printf("PHP %s; JIT %s; median microseconds\n", PHP_VERSION, ini_get('opcache.jit'));
printf("%-34s%8s%8s%8s\n", 'rows', '1', '12', '100');
foreach ([
    'arrays' => static fn(int $n): string => json_encode($db->table('products')->select(...$columns)->orderBy('id')->limit($n)->get(), JSON_THROW_ON_ERROR),
    'records' => static fn(int $n): string => json_encode($db->table('products')->select(...$columns)->orderBy('id')->limit($n)->into(ProductView::class)->get(), JSON_THROW_ON_ERROR),
    'models, read only' => static fn(int $n): string => (string) count(BenchProduct::query()->select(...$columns)->orderBy('id')->limit($n)->get()),
    'models' => static fn(int $n): string => json_encode(BenchProduct::query()->select(...$columns)->orderBy('id')->limit($n)->get(), JSON_THROW_ON_ERROR),
    'models, every column with 2 dates' => static fn(int $n): string => json_encode(BenchProduct::query()->orderBy('id')->limit($n)->get(), JSON_THROW_ON_ERROR),
] as $mode => $work) {
    printf('%-34s', $mode);
    foreach ([1 => 1_000, 12 => 500, 100 => 100] as $size => $repeats) {
        $samples = [];
        for ($sample = -1; $sample < 11; ++$sample) {
            $start = hrtime(true);
            for ($run = 0; $run < $repeats; ++$run) {
                $work($size);
            }
            if ($sample >= 0) {
                $samples[] = (hrtime(true) - $start) / $repeats / 1_000;
            }
        }
        sort($samples);
        printf('%8.1f', $samples[5]);
    }
    echo "\n";
}
