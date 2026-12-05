<?php

namespace App\Service;

use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Adresses d'envoi des e-mails, une par association (table compte.expediteur). La clé est
 * aussi le nom du transport Symfony Mailer à utiliser.
 */
class Expediteurs
{
    /** @param array<string, string> $dsn le transport de chaque clé, tel que configuré (MAILER_DSN_<CLE>) */
    public function __construct(private Connection $base, #[Autowire(param: 'app.dsn_envoi')] private array $dsn = []) {}

    /**
     * Un e-mail peut-il partir de cette adresse ? Non quand son transport n'est pas configuré (aucune variable
     * MAILER_DSN_<CLE>) : le transport nul avale les messages sans rien dire.
     */
    public function configure(string $cle): bool
    {
        $dsn = trim((string) ($this->dsn[$cle] ?? ''));

        return '' !== $dsn && !str_starts_with($dsn, 'null:');
    }

    /** @return list<array{cle: string, association: ?string, adresse: string, nom: string, par_defaut: bool, configure: bool}> */
    public function liste(): array
    {
        return array_map(fn (array $e) => $e + ['par_defaut' => (bool) $e['par_defaut'], 'configure' => $this->configure($e['cle'])],
            $this->base->fetchAllAssociative(
                'select cle, association_id::text as association, adresse::text as adresse, nom, par_defaut
                 from compte.expediteur order by par_defaut desc, nom'));
    }

    /** L'expéditeur demandé, ou celui par défaut. */
    public function trouver(?string $cle): array
    {
        foreach ($this->liste() as $e) {
            if ($cle ? $e['cle'] === $cle : $e['par_defaut']) {
                return $e;
            }
        }
        throw new \InvalidArgumentException($cle ? "Expéditeur inconnu : « $cle »." : 'Aucun expéditeur par défaut.');
    }
}
