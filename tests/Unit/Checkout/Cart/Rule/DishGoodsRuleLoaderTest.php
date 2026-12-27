<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Checkout\Cart\Rule;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ShopBite\Checkout\Cart\Rule\DishGoodsRule;
use ShopBite\Checkout\Cart\Rule\DishGoodsRuleLoader;
use Shopware\Core\Checkout\Cart\AbstractRuleLoader;
use Shopware\Core\Checkout\Cart\CachedRuleLoader;
use Shopware\Core\Checkout\Cart\Rule\GoodsPriceRule;
use Shopware\Core\Checkout\Cart\Rule\LineItemRule;
use Shopware\Core\Checkout\Cart\RuleLoader;
use Shopware\Core\Content\Rule\RuleCollection;
use Shopware\Core\Content\Rule\RuleEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Rule\Container\AndRule;
use Shopware\Core\Framework\Rule\Container\OrRule;
use Shopware\Core\Framework\Rule\Rule;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Loader\XmlFileLoader;

#[CoversClass(DishGoodsRule::class)]
#[CoversClass(DishGoodsRuleLoader::class)]
class DishGoodsRuleLoaderTest extends TestCase
{
    public function testRulesOfTheLoaderAreWrapped(): void
    {
        $rules = new DishGoodsRuleLoader($this->returning(self::rules()))->load(Context::createDefaultContext());

        $this->assertSame(['and' => ['or' => [DishGoodsRule::class, LineItemRule::class]]], self::classes($rules));
        $this->assertNull($rules->get('unreadable')?->getPayload());
    }

    public function testWrappedRulesAreNotWrappedAgain(): void
    {
        // the same objects every time, as a loader or a cache that keeps them would hand them out
        $loader = new DishGoodsRuleLoader(new DishGoodsRuleLoader($this->returning(self::rules())));
        $first = self::condition($loader->load(Context::createDefaultContext()));
        $second = self::condition($loader->load(Context::createDefaultContext()));

        $this->assertInstanceOf(DishGoodsRule::class, $first);
        $this->assertSame($first, $second);
        $this->assertInstanceOf(GoodsPriceRule::class, $first->getVars()['condition']);
    }

    public function testRulesCachedByTheVersionBeforeAreWrapped(): void
    {
        // Shopware's own definitions of both loaders, with the ones of this plugin
        $container = new ContainerBuilder();
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->never())->method('search');
        $cache = new ArrayAdapter();
        $cache->get(CachedRuleLoader::CACHE_KEY, self::rules(...));
        $container->register('rule.repository')->setSynthetic(true);
        $container->register('cache.object')->setSynthetic(true);
        foreach ([self::shopware(), self::plugin()] as $definitions) {
            foreach ([RuleLoader::class, CachedRuleLoader::class, DishGoodsRuleLoader::class] as $id) {
                if ($definitions->hasDefinition($id)) {
                    $container->setDefinition($id, $definitions->getDefinition($id)->setPublic(true));
                }
            }
        }
        $container->compile();
        $container->set('rule.repository', $repository);
        $container->set('cache.object', $cache);

        $loader = $container->get(RuleLoader::class);
        $this->assertInstanceOf(DishGoodsRuleLoader::class, $loader);
        $this->assertInstanceOf(CachedRuleLoader::class, $loader->getDecorated());
        $this->assertInstanceOf(RuleLoader::class, $loader->getDecorated()->getDecorated());
        $this->assertInstanceOf(DishGoodsRule::class, self::condition($loader->load(Context::createDefaultContext())));
    }

    private static function shopware(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $directory = \dirname((string) new \ReflectionClass(RuleLoader::class)->getFileName(), 2) . '/DependencyInjection';
        $locator = new FileLocator($directory);
        // XML in 6.7.5, PHP later
        is_file($directory . '/cart.php')
            ? new PhpFileLoader($container, $locator)->load('cart.php')
            : new XmlFileLoader($container, $locator)->load('cart.xml');

        return $container;
    }

    private static function plugin(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        new XmlFileLoader($container, new FileLocator(\dirname(__DIR__, 5) . '/src/Resources/config'))->load('services.xml');

        return $container;
    }

    private function returning(RuleCollection $rules): AbstractRuleLoader
    {
        $loader = $this->createStub(AbstractRuleLoader::class);
        $loader->method('load')->willReturn($rules);

        return $loader;
    }

    private static function rules(): RuleCollection
    {
        $minimum = new RuleEntity();
        $minimum->setId('minimum');
        $minimum->setPayload(new AndRule([new OrRule([new GoodsPriceRule(Rule::OPERATOR_GTE, 30.0), new LineItemRule()])]));
        $unreadable = new RuleEntity();
        $unreadable->setId('unreadable');
        $unreadable->setPayload(null);

        return new RuleCollection([$minimum, $unreadable]);
    }

    private static function condition(RuleCollection $rules): ?Rule
    {
        return self::alternatives($rules)[0] ?? null;
    }

    /**
     * @return array{and: array{or: list<class-string>}}
     */
    private static function classes(RuleCollection $rules): array
    {
        return ['and' => ['or' => array_map(static fn (Rule $rule): string => $rule::class, self::alternatives($rules))]];
    }

    /**
     * @return list<Rule>
     */
    private static function alternatives(RuleCollection $rules): array
    {
        $and = $rules->get('minimum')?->getPayload();
        \assert($and instanceof AndRule);
        $or = $and->getRules()[0];
        \assert($or instanceof OrRule);

        return $or->getRules();
    }
}
