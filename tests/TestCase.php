<?php

declare(strict_types=1);

namespace Kintai\Bundles\StorePhotos\Tests;

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Log\Logger as IlluminateLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory as ValidationFactory;
use Kintai\Contract\Droits\DroitsMagasin;
use Kintai\Contract\Notifications\Notificateur;
use Monolog\Handler\TestHandler;
use Monolog\Logger as MonologLogger;
use PHPUnit\Framework\TestCase as BaseTestCase;
use ReflectionProperty;

/**
 * Mini-conteneur Illuminate : traducteur (langues du bundle), base SQLite en mémoire avec les migrations du bundle, un
 * disque `local` temporaire (supprimé en fin de test) et les tables `users`, `stores`, `store_user`, `role_assignments` et
 * `role_permissions` du noyau (colonnes réelles utiles au bundle) et un faux `DroitsMagasin`. Les tables de rôles ne servent
 * plus qu'à `Destinataires` (liste des détenteurs d'une clé, absente du contrat).
 */
abstract class TestCase extends BaseTestCase
{
    protected Capsule $capsule;

    /** Faux service de droits du noyau, lié au conteneur (contrat, révision 6). */
    protected DroitsMagasinFaux $droitsMagasin;

    /** Faux notificateur du noyau : garde chaque envoi et peut échouer. */
    protected NotificateurEnregistre $notifications;

    /** Journal en mémoire (avertissements du bundle). */
    protected TestHandler $journal;

    /** Racine du disque `local` de test. */
    protected string $racineDisque;

    protected function setUp(): void
    {
        parent::setUp();

        $conteneur = new Container;
        Container::setInstance($conteneur);

        $chargeur = new FileLoader(new Filesystem, dirname(__DIR__).'/lang');
        $chargeur->addJsonPath(dirname(__DIR__).'/lang');
        $conteneur->instance('translator', new Translator($chargeur, 'fr'));

        // `ValidationException::withMessages` s'appuie sur la fabrique de validateurs du conteneur.
        $conteneur->instance('validator', new ValidationFactory($conteneur->make('translator'), $conteneur));

        $this->capsule = new Capsule($conteneur);
        $this->capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $this->capsule->setAsGlobal();
        $conteneur->instance('db', $this->capsule->getDatabaseManager());
        // Sans gestionnaire de transactions, `DB::transaction` ne fonctionne pas dans ce mini-conteneur.
        $conteneur->instance('db.transactions', new DatabaseTransactionsManager);
        $conteneur->instance('db.schema', $this->capsule->getConnection()->getSchemaBuilder());

        $this->racineDisque = sys_get_temp_dir().DIRECTORY_SEPARATOR.'kintai-photos-'.bin2hex(random_bytes(6));
        $conteneur->instance('config', new Repository(['database' => ['default' => 'default'], 'filesystems' => ['default' => 'local', 'disks' => ['local' => ['driver' => 'local', 'root' => $this->racineDisque]]]]));
        $conteneur->instance('filesystem', new FilesystemManager($conteneur));

        Facade::clearResolvedInstances();
        // `setFacadeApplication` exige le contrat `Application` du framework complet ; un simple conteneur suffit aux façades.
        (new ReflectionProperty(Facade::class, 'app'))->setValue(null, $conteneur);

        $this->journal = new TestHandler;
        $conteneur->instance('log', new IlluminateLogger(new MonologLogger('test', [$this->journal])));

        $this->droitsMagasin = new DroitsMagasinFaux;
        $conteneur->instance(DroitsMagasin::class, $this->droitsMagasin);

        $this->notifications = new NotificateurEnregistre;
        $conteneur->instance(Notificateur::class, $this->notifications);

        $this->tablesDuNoyau();

        foreach (glob(dirname(__DIR__).'/database/migrations/*.php') ?: [] as $migration) {
            (require $migration)->up();
        }
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->racineDisque);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);

        parent::tearDown();
    }

    protected function langue(string $code): void
    {
        Container::getInstance()->make('translator')->setLocale($code);
    }

    /** Colonnes du noyau (database/migrations/tenant : users, stores, rôles) utiles au bundle. */
    private function tablesDuNoyau(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('nom');
            $table->boolean('actif')->default(true);
        });

        Schema::create('store_user', function (Blueprint $table) {
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('user_id');
            $table->boolean('actif')->default(true);
        });

        Schema::create('stores', function (Blueprint $table) {
            $table->id();
            $table->string('nom');
            $table->string('fuseau', 64);
            $table->unsignedTinyInteger('semaine_debut')->default(1);
            $table->boolean('actif')->default(true);
            $table->timestamp('created_at')->nullable();
            $table->softDeletes();
        });

        Schema::create('role_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('role_id');
            $table->string('cle');
        });

        Schema::create('role_assignments', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('role_id');
            $table->unsignedBigInteger('store_id')->nullable();
        });
    }

    protected function utilisateur(int $id, string $nom, bool $actif = true): void
    {
        DB::table('users')->insert(['id' => $id, 'nom' => $nom, 'actif' => $actif]);
    }

    /** Rattache un utilisateur à un magasin (appartenance `store_user`). */
    protected function affecter(int $userId, int $storeId, bool $actif = true): void
    {
        DB::table('store_user')->insert(['store_id' => $storeId, 'user_id' => $userId, 'actif' => $actif]);
    }

    protected function magasin(int $id, string $fuseau = 'Europe/Paris', int $semaineDebut = 1, ?string $creeLe = null, ?string $supprimeLe = null): void
    {
        DB::table('stores')->insert(['id' => $id, 'nom' => "Magasin {$id}", 'fuseau' => $fuseau, 'semaine_debut' => $semaineDebut, 'created_at' => $creeLe, 'deleted_at' => $supprimeLe]);
    }

    /**
     * Donne des permissions à un utilisateur : global (`$magasinId` nul) ou propre à un magasin. Alimente le faux
     * `DroitsMagasin` et, pour `Destinataires`, un rôle sur mesure dans les tables de rôles du noyau.
     *
     * @param  list<string>  $cles
     */
    protected function droits(int $userId, array $cles, ?int $magasinId = null): void
    {
        $this->droitsMagasin->accorder($userId, $cles, $magasinId);

        $roleId = (int) DB::table('role_permissions')->max('role_id') + 1;

        foreach ($cles as $cle) {
            DB::table('role_permissions')->insert(['role_id' => $roleId, 'cle' => $cle]);
        }

        DB::table('role_assignments')->insert(['user_id' => $userId, 'role_id' => $roleId, 'store_id' => $magasinId]);
    }

    /** Image de test (octets) générée par GD. */
    protected function image(string $format = 'jpeg', int $largeur = 300, int $hauteur = 200): string
    {
        $im = imagecreatetruecolor($largeur, $hauteur);
        imagefilledrectangle($im, 0, 0, intdiv($largeur, 2), $hauteur, (int) imagecolorallocate($im, 200, 30, 30));
        ob_start();
        match ($format) {
            'png' => imagepng($im),
            'webp' => imagewebp($im),
            'gif' => imagegif($im),
            default => imagejpeg($im, null, 90),
        };

        return (string) ob_get_clean();
    }
}
