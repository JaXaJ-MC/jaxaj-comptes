<?php

namespace App\Service;

use App\Entity\Compte;
use App\Entity\Jeton;
use App\Exception\EnvoiImpossible;
use App\Repository\CompteRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Uid\Uuid;

/**
 * « Transformer en compte » : crée le compte d'une personne de l'annuaire et lui envoie un
 * lien pour choisir son mot de passe. Gère aussi le mot de passe oublié.
 */
class Invitations
{
    public function __construct(
        private EntityManagerInterface $em,
        private CompteRepository $comptes,
        private Jetons $jetons,
        private MailerInterface $mailer,
        private Expediteurs $expediteurs,
        private string $urlPublique,
        private LoggerInterface $logger,
    ) {}

    /**
     * @param ?string $expediteur clé de l'adresse d'envoi (mere, bearn…) ; celle par défaut si vide
     * @return array{0: Compte, 1: string} le compte et le lien d'activation
     */
    public function inviter(Uuid $personne, string $email, array $droits = [], ?string $expediteur = null): array
    {
        $expediteur = $this->expediteurs->trouver($expediteur)['cle'];
        $this->exigerConfigure($expediteur);
        if (!$this->comptes->personneExiste($personne)) {
            throw new \InvalidArgumentException('Personne inconnue dans l\'annuaire.');
        }
        $compte = $this->comptes->findOneBy(['personneId' => $personne]);
        if ($compte && $compte->estActive()) {
            throw new \LogicException('Cette personne a déjà un compte actif.');
        }
        $autre = $this->comptes->parEmail($email);
        if ($autre && (!$compte || $autre->getId() != $compte->getId())) {
            throw new \LogicException('Cette adresse e-mail est déjà utilisée par un autre compte.');
        }
        if (!$compte) {
            $compte = new Compte($personne, trim($email));
            $this->em->persist($compte);
        } else {
            $compte->setEmail(trim($email));
        }
        $compte->marquerInvite();
        $compte->setExpediteur($expediteur);
        $this->em->flush();
        $this->comptes->attribuer($compte, $droits);

        $lien = $this->url('/compte/activer/', $this->jetons->creer($compte, Jeton::INVITATION, '+7 days'));
        try {
            $this->envoyer($compte, 'Votre compte JaXaJ MC', 'email/invitation.html.twig', $lien);
        } catch (EnvoiImpossible $e) {
            // Le compte existe : on le dit, pour qu'on renvoie l'invitation (avec une autre adresse d'envoi si besoin).
            throw new EnvoiImpossible($e->getMessage().' Le compte est créé : renvoyez l\'invitation depuis sa fiche, avec une autre adresse d\'envoi si celle-ci ne marche pas.',
                $compte, $lien, $e->getPrevious());
        }

        return [$compte, $lien];
    }

    /** Envoie un lien de réinitialisation si le compte existe ; ne dit jamais s'il existe. */
    public function motDePasseOublie(string $email): void
    {
        $compte = $this->comptes->parEmail($email);
        if (!$compte || !$compte->estActif()) {
            return;
        }
        $usage = $compte->estActive() ? Jeton::REINITIALISATION : Jeton::INVITATION;
        $chemin = $compte->estActive() ? '/compte/reinitialiser/' : '/compte/activer/';
        $lien = $this->url($chemin, $this->jetons->creer($compte, $usage, '+2 hours'));
        try {
            $this->envoyer($compte, 'Réinitialisation de votre mot de passe JaXaJ MC',
                'email/reinitialisation.html.twig', $lien);
        } catch (EnvoiImpossible $e) {
            // On ne dit rien à la personne (ce serait révéler que le compte existe) : l'échec va au journal.
            $this->logger->error('Mot de passe oublié : '.$e->getMessage(), ['compte' => (string) $compte->getId()]);
        }
    }

    /** @throws EnvoiImpossible si le transport de cette adresse d'envoi n'est pas configuré */
    private function exigerConfigure(string $cle): void
    {
        if (!$this->expediteurs->configure($cle)) {
            $e = $this->expediteurs->trouver($cle);
            throw new EnvoiImpossible(sprintf('L\'adresse d\'envoi « %s » (%s) n\'est pas configurée sur le serveur : aucun e-mail ne peut en partir. Choisissez une autre adresse d\'envoi, ou faites configurer celle-ci (mot de passe d\'application).', $e['nom'], $e['adresse']));
        }
    }

    private static function cause(\Throwable $e): string
    {
        $brut = $e->getMessage();

        return match (true) {
            str_contains($brut, '535') || false !== stripos($brut, 'authenticat') => 'l\'adresse refuse le mot de passe d\'application (révoqué, changé, ou validation en deux étapes désactivée)',
            false !== stripos($brut, 'could not be established') || false !== stripos($brut, 'timed out') => 'le serveur de messagerie est injoignable',
            default => 'erreur « '.mb_substr(trim((string) preg_replace('/\s+/', ' ', $brut)), 0, 200).' »',
        };
    }

    private function url(string $chemin, string $jeton): string
    {
        return rtrim($this->urlPublique, '/').$chemin.$jeton;
    }

    /** Envoie depuis l'adresse qui a invité le compte (ou celle par défaut). */
    private function envoyer(Compte $compte, string $sujet, string $gabarit, string $lien): void
    {
        $expediteur = $this->expediteurs->trouver($compte->getExpediteur());
        $this->exigerConfigure($expediteur['cle']);
        $email = (new TemplatedEmail())
            ->from(new Address($expediteur['adresse'], $expediteur['nom']))
            ->to($compte->getEmail())
            ->subject($sujet)
            ->htmlTemplate($gabarit)
            ->context(['lien' => $lien, 'signature' => $expediteur['nom']]);
        $email->getHeaders()->addTextHeader('X-Transport', $expediteur['cle']);
        try {
            $this->mailer->send($email);
        } catch (TransportExceptionInterface $e) {
            throw new EnvoiImpossible(sprintf('Le message n\'a pas pu partir de « %s » (%s) : %s.', $expediteur['nom'], $expediteur['adresse'], self::cause($e)), null, null, $e);
        }
    }
}
