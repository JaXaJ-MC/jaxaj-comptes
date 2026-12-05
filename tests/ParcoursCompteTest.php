<?php

namespace App\Tests;

use App\Service\Invitations;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Parcours complet : invitation, choix du mot de passe, connexion, contenu du JWT,
 * renouvellement, droits d'administration, mot de passe oublié.
 * Chaque test est annulé à la fin (DAMA) : la base de test reste vide.
 */
class ParcoursCompteTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    private function personne(string $nom): Uuid
    {
        $id = static::getContainer()->get(Connection::class)
            ->fetchOne('select annuaire.creer_personne(:nom, :prenom)', ['nom' => $nom, 'prenom' => 'Test']);

        return Uuid::fromString($id);
    }

    /** Crée un compte par le service et renvoie le lien d'activation. */
    private function inviter(string $email, array $droits = [], ?string $expediteur = null): string
    {
        [, $lien] = static::getContainer()->get(Invitations::class)
            ->inviter($this->personne('P'.random_int(1, 1_000_000)), $email, $droits, $expediteur);

        return parse_url($lien, PHP_URL_PATH);
    }

    private function activer(string $chemin, string $mdp): void
    {
        $this->client->request('POST', $chemin, ['mot_de_passe' => $mdp, 'confirmation' => $mdp]);
        self::assertResponseIsSuccessful();
    }

    private function connexion(string $email, string $mdp): array
    {
        $this->client->jsonRequest('POST', '/api/connexion', ['email' => $email, 'mot_de_passe' => $mdp]);

        return json_decode($this->client->getResponse()->getContent(), true) ?? [];
    }

    private function contenuJwt(string $jwt): array
    {
        return json_decode(base64_decode(strtr(explode('.', $jwt)[1], '-_', '+/')), true);
    }

    public function testInvitationPuisConnexion(): void
    {
        $chemin = $this->inviter('jean@example.org', ['membres:admin']);
        self::assertEmailCount(1);
        self::assertEmailHtmlBodyContains(self::getMailerMessage(), $chemin);

        // Avant activation : connexion refusée.
        $this->connexion('jean@example.org', 'peu importe');
        self::assertResponseStatusCodeSame(401);

        // Page d'activation, erreurs de saisie, puis mot de passe accepté.
        $this->client->request('GET', $chemin);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('p.doux', 'jean@example.org');
        $this->client->request('POST', $chemin, ['mot_de_passe' => 'court', 'confirmation' => 'court']);
        self::assertResponseStatusCodeSame(422);
        $this->client->request('POST', $chemin, ['mot_de_passe' => 'une phrase assez longue', 'confirmation' => 'autre chose encore']);
        self::assertResponseStatusCodeSame(422);
        $this->activer($chemin, 'une phrase assez longue');

        // Le lien ne sert qu'une fois.
        $this->client->request('GET', $chemin);
        self::assertResponseStatusCodeSame(410);

        // Connexion : JWT avec la personne et les droits, et jeton de renouvellement.
        $this->connexion('jean@example.org', 'mauvais mot de passe');
        self::assertResponseStatusCodeSame(401);
        $reponse = $this->connexion('JEAN@example.org', 'une phrase assez longue');
        self::assertResponseIsSuccessful();
        $jwt = $this->contenuJwt($reponse['token']);
        self::assertSame(['membres:admin'], $jwt['droits']);
        self::assertTrue(Uuid::isValid($jwt['personne']));
        self::assertLessThanOrEqual(900, $jwt['exp'] - $jwt['iat']);

        $this->client->request('GET', '/api/moi', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$reponse['token']]);
        self::assertResponseIsSuccessful();
        $moi = json_decode($this->client->getResponse()->getContent(), true);
        self::assertSame('jean@example.org', $moi['email']);
        self::assertNotNull($moi['derniere_connexion']);

        // Le jeton de renouvellement est dans un cookie HttpOnly, pas dans la réponse.
        self::assertArrayNotHasKey('refresh_token', $reponse);
        $cookie = $this->client->getCookieJar()->get('refresh_token', '/api/connexion');
        self::assertNotNull($cookie);
        self::assertTrue($cookie->isHttpOnly());
        self::assertSame('strict', strtolower($cookie->getSameSite()));

        // Renouvellement par le cookie ; l'ancien jeton ne sert plus.
        $this->client->request('POST', '/api/connexion/renouveler');
        self::assertResponseIsSuccessful();
        self::assertArrayHasKey('token', json_decode($this->client->getResponse()->getContent(), true));
        $nouveau = $this->client->getCookieJar()->get('refresh_token', '/api/connexion');
        self::assertNotSame($cookie->getValue(), $nouveau->getValue());
        $this->client->getCookieJar()->set($cookie);
        $this->client->request('POST', '/api/connexion/renouveler');
        self::assertResponseStatusCodeSame(401);

        // Déconnexion : le jeton est invalidé et le cookie effacé.
        $this->client->getCookieJar()->set($nouveau);
        $this->client->request('POST', '/api/connexion/deconnexion');
        self::assertResponseIsSuccessful();
        self::assertNull($this->client->getCookieJar()->get('refresh_token', '/api/connexion'));
        $this->client->getCookieJar()->set($nouveau);
        $this->client->request('POST', '/api/connexion/renouveler');
        self::assertResponseStatusCodeSame(401);

        // Sans jeton : refusé.
        $this->client->request('GET', '/api/moi');
        self::assertResponseStatusCodeSame(401);
    }

    public function testTransformerEnCompteReserveAuxAdministrateurs(): void
    {
        $this->activer($this->inviter('admin@example.org', ['comptes:admin']), 'mot de passe administrateur');
        $this->activer($this->inviter('simple@example.org', ['membres:accueil']), 'mot de passe utilisateur');
        $admin = $this->connexion('admin@example.org', 'mot de passe administrateur')['token'];
        $simple = $this->connexion('simple@example.org', 'mot de passe utilisateur')['token'];
        $personne = (string) $this->personne('Nouvelle');
        $demande = ['personne' => $personne, 'email' => 'nouvelle@example.org', 'droits' => ['membres:accueil']];

        $this->client->jsonRequest('POST', '/api/comptes', $demande, ['HTTP_AUTHORIZATION' => 'Bearer '.$simple]);
        self::assertResponseStatusCodeSame(403);

        $this->client->jsonRequest('POST', '/api/comptes', $demande, ['HTTP_AUTHORIZATION' => 'Bearer '.$admin]);
        self::assertResponseStatusCodeSame(201);
        self::assertEmailCount(1);
        self::assertSame(['membres:accueil'], json_decode($this->client->getResponse()->getContent(), true)['droits']);

        // Même adresse pour une autre personne : conflit. Personne inconnue : 404. Droit mal formé : 400.
        $autre = ['personne' => (string) $this->personne('Autre'), 'email' => 'NOUVELLE@example.org'];
        $this->client->jsonRequest('POST', '/api/comptes', $autre, ['HTTP_AUTHORIZATION' => 'Bearer '.$admin]);
        self::assertResponseStatusCodeSame(409);
        $this->client->jsonRequest('POST', '/api/comptes', ['personne' => (string) Uuid::v7(), 'email' => 'x@example.org'],
            ['HTTP_AUTHORIZATION' => 'Bearer '.$admin]);
        self::assertResponseStatusCodeSame(404);
        $this->client->jsonRequest('POST', '/api/comptes', ['personne' => $personne, 'email' => 'y@example.org', 'droits' => ['tout']],
            ['HTTP_AUTHORIZATION' => 'Bearer '.$admin]);
        self::assertResponseStatusCodeSame(400);

        $this->client->request('GET', '/api/comptes', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$admin]);
        self::assertResponseIsSuccessful();
        self::assertCount(3, json_decode($this->client->getResponse()->getContent(), true));

        // Le compte d'une personne donnée, ou aucun.
        $this->client->request('GET', '/api/comptes?personne='.$personne, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$admin]);
        self::assertSame(['nouvelle@example.org'], array_column(json_decode($this->client->getResponse()->getContent(), true), 'email'));
        $this->client->request('GET', '/api/comptes?personne='.$this->personne('Sans compte'), server: ['HTTP_AUTHORIZATION' => 'Bearer '.$admin]);
        self::assertSame([], json_decode($this->client->getResponse()->getContent(), true));

        // Modifier les droits d'un compte existant, le désactiver : administration seulement.
        $this->client->request('GET', '/api/comptes?personne='.$personne, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$admin]);
        $id = json_decode($this->client->getResponse()->getContent(), true)[0]['id'];
        $this->client->jsonRequest('PATCH', '/api/comptes/'.$id, ['droits' => ['membres:accueil', 'membres:admin']], ['HTTP_AUTHORIZATION' => 'Bearer '.$simple]);
        self::assertResponseStatusCodeSame(403);
        $this->client->jsonRequest('PATCH', '/api/comptes/'.$id, ['droits' => ['membres:accueil', 'membres:admin']], ['HTTP_AUTHORIZATION' => 'Bearer '.$admin]);
        self::assertSame(['membres:accueil', 'membres:admin'], json_decode($this->client->getResponse()->getContent(), true)['droits']);
        $this->client->jsonRequest('PATCH', '/api/comptes/'.$id, ['droits' => ['membres:admin'], 'actif' => false], ['HTTP_AUTHORIZATION' => 'Bearer '.$admin]);
        $reponse = json_decode($this->client->getResponse()->getContent(), true);
        self::assertSame([['membres:admin'], false], [$reponse['droits'], $reponse['actif']]);

        // Rattacher le compte à une autre fiche (fusion de doublons) ; pas à une fiche qui en a déjà un.
        $autreFiche = (string) $this->personne('Doublon');
        $this->client->jsonRequest('PATCH', '/api/comptes/'.$id, ['personne' => $autreFiche], ['HTTP_AUTHORIZATION' => 'Bearer '.$admin]);
        self::assertSame($autreFiche, json_decode($this->client->getResponse()->getContent(), true)['personne']);
        $this->client->request('GET', '/api/moi', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$admin]);
        $ficheAdmin = json_decode($this->client->getResponse()->getContent(), true)['personne'];
        $this->client->jsonRequest('PATCH', '/api/comptes/'.$id, ['personne' => $ficheAdmin], ['HTTP_AUTHORIZATION' => 'Bearer '.$admin]);
        self::assertResponseStatusCodeSame(409);
    }

    public function testMotDePasseOublie(): void
    {
        $this->activer($this->inviter('oubli@example.org'), 'ancien mot de passe');

        // Adresse inconnue : même réponse, aucun e-mail.
        $this->client->request('POST', '/compte/mot-de-passe-oublie', ['email' => 'inconnu@example.org']);
        self::assertResponseIsSuccessful();
        self::assertEmailCount(0);

        $this->client->request('POST', '/compte/mot-de-passe-oublie', ['email' => 'oubli@example.org']);
        self::assertResponseIsSuccessful();
        self::assertEmailCount(1);
        preg_match('#http://localhost(/compte/reinitialiser/[0-9a-f.]+)#', self::getMailerMessage()->getHtmlBody(), $m);
        $this->activer($m[1], 'nouveau mot de passe');

        $this->connexion('oubli@example.org', 'ancien mot de passe');
        self::assertResponseStatusCodeSame(401);
        $this->connexion('oubli@example.org', 'nouveau mot de passe');
        self::assertResponseIsSuccessful();
    }

    public function testChoixDeLExpediteur(): void
    {
        // L'expéditeur se lit dans l'adresse et le nom affichés, propres à chaque association.
        // (Le transport est choisi par l'en-tête X-Transport, que Symfony retire avant l'envoi.)
        $de = fn (int $i = 0) => self::getMailerMessage($i)->getFrom()[0];

        // Par défaut : l'association mère.
        $this->inviter('defaut@example.org');
        self::assertSame('JaXaJ MC', $de()->getName());
        self::assertSame('mc.jaxaj@gmail.com', $de()->getAddress());

        // Invitation envoyée par le Béarn, et le mot de passe oublié repart de la même adresse.
        $this->activer($this->inviter('bearnais@example.org', [], 'bearn'), 'mot de passe béarnais');
        self::assertSame('bearn.jaxaj@gmail.com', $de(1)->getAddress());
        self::assertEmailHtmlBodyContains(self::getMailerMessage(1), 'JaXaJ MC Béarn');
        $this->client->request('POST', '/compte/mot-de-passe-oublie', ['email' => 'bearnais@example.org']);
        self::assertSame('bearn.jaxaj@gmail.com', $de()->getAddress());

        // Par l'API : liste des expéditeurs (avec ceux qui sont configurés), choix du Béarn, expéditeur inconnu refusé.
        $this->activer($this->inviter('chef@example.org', ['comptes:admin']), 'mot de passe du chef');
        $admin = ['HTTP_AUTHORIZATION' => 'Bearer '.$this->connexion('chef@example.org', 'mot de passe du chef')['token']];
        $this->client->request('GET', '/api/expediteurs', server: $admin);
        $liste = json_decode($this->client->getResponse()->getContent(), true);
        self::assertSame(['mere', 'bearn', 'euskadi', 'productions'], array_column($liste, 'cle'));
        self::assertSame([true, true, false, true], array_column($liste, 'configure'));   // Euskadi : aucun transport
        $this->client->jsonRequest('POST', '/api/comptes', ['personne' => (string) $this->personne('Bea'),
            'email' => 'bea@example.org', 'expediteur' => 'bearn'], $admin);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('bearn', json_decode($this->client->getResponse()->getContent(), true)['expediteur']);
        $this->client->jsonRequest('POST', '/api/comptes', ['personne' => (string) $this->personne('X'),
            'email' => 'x@example.org', 'expediteur' => 'paris'], $admin);
        self::assertResponseStatusCodeSame(400);
    }

    /** Si l'e-mail ne peut pas partir, on le dit au lieu d'annoncer un envoi qui n'a pas eu lieu. */
    public function testEnvoiImpossible(): void
    {
        $this->activer($this->inviter('chef@example.org', ['comptes:admin']), 'mot de passe du chef');
        $admin = ['HTTP_AUTHORIZATION' => 'Bearer '.$this->connexion('chef@example.org', 'mot de passe du chef')['token']];
        $base = static::getContainer()->get(Connection::class);
        $reponse = fn () => json_decode($this->client->getResponse()->getContent(), true);

        // Adresse d'envoi non configurée (Euskadi) : refusé avant de créer quoi que ce soit.
        $euskadi = $this->personne('Basque');
        $this->client->jsonRequest('POST', '/api/comptes', ['personne' => (string) $euskadi, 'email' => 'basque@example.org', 'expediteur' => 'euskadi'], $admin);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('adresse_non_configuree', $reponse()['code']);
        self::assertStringContainsString('n\'est pas configurée', $reponse()['erreur']);
        self::assertStringContainsString('euskadi.jaxaj@gmail.com', $reponse()['erreur']);
        self::assertSame(0, (int) $base->fetchOne('select count(*) from compte.compte where email = :e', ['e' => 'basque@example.org']));

        // Serveur de messagerie qui répond mal (Productions : port fermé) : le compte est créé, l'erreur est claire.
        $prod = $this->personne('Prod');
        $this->client->jsonRequest('POST', '/api/comptes', ['personne' => (string) $prod, 'email' => 'prod@example.org', 'expediteur' => 'productions'], $admin);
        self::assertResponseStatusCodeSame(502);
        $r = $reponse();
        self::assertSame('envoi_echoue', $r['code']);
        self::assertStringContainsString('n\'a pas pu partir', $r['erreur']);
        self::assertStringContainsString('prod.jaxaj@gmail.com', $r['erreur']);
        self::assertStringContainsString('renvoyez l\'invitation', $r['erreur']);
        self::assertSame('prod@example.org', $r['compte']['email']);
        self::assertSame(1, (int) $base->fetchOne('select count(*) from compte.compte where email = :e', ['e' => 'prod@example.org']));

        // On renvoie avec une autre adresse d'envoi (et une adresse de destination corrigée) : ça part, depuis la nouvelle.
        $this->client->jsonRequest('POST', '/api/comptes', ['personne' => (string) $prod, 'email' => 'prod.corrige@example.org', 'expediteur' => 'bearn'], $admin);
        self::assertResponseStatusCodeSame(201);
        $compte = $reponse();
        self::assertSame(['prod.corrige@example.org', 'bearn'], [$compte['email'], $compte['expediteur']]);
        self::assertSame('bearn.jaxaj@gmail.com', self::getMailerMessage()->getFrom()[0]->getAddress());
        self::assertSame('prod.corrige@example.org', self::getMailerMessage()->getTo()[0]->getAddress());

        // Mot de passe oublié depuis une adresse en panne : la personne n'apprend rien (même réponse que pour une adresse
        // inconnue), l'échec va au journal.
        $base->executeStatement("update compte.compte set expediteur = 'productions' where email = 'chef@example.org'");
        $this->client->request('POST', '/compte/mot-de-passe-oublie', ['email' => 'chef@example.org']);
        $enPanne = [$this->client->getResponse()->getStatusCode(), $this->client->getResponse()->getContent()];
        $this->client->request('POST', '/compte/mot-de-passe-oublie', ['email' => 'inconnu@example.org']);
        self::assertSame($enPanne, [$this->client->getResponse()->getStatusCode(), $this->client->getResponse()->getContent()]);
    }
}
