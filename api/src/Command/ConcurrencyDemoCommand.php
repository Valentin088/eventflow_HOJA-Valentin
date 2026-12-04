<?php

namespace App\Command;

use App\Entity\Event;
use App\Entity\Registration;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Démonstration de concurrence du ticket 1 : lance N requêtes HTTP parallèles
 * sur un événement de jauge 3 et vérifie qu'exactement 3 inscriptions réussissent.
 */
#[AsCommand(
    name: 'app:demo:concurrency',
    description: 'Simule 10 inscriptions HTTP simultanées sur un événement de jauge 3',
)]
final class ConcurrencyDemoCommand
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserPasswordHasherInterface $hasher,
    ) {
    }

    public function __invoke(OutputInterface $output): int
    {
        $baseUrl = 'http://localhost:8000';
        $capacity = 3;
        $parallelUsers = 10;

        $users = [];
        for ($i = 1; $i <= $parallelUsers; ++$i) {
            $email = sprintf('concurrency-%d@eventflow.test', $i);
            $user = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
            if (!$user) {
                $user = new User($email);
                $user->setPassword($this->hasher->hashPassword($user, 'password'));
                $this->em->persist($user);
            }
            $users[] = $user;
        }

        $event = (new Event())
            ->setTitle('Test concurrence - Atelier réparation vélo')
            ->setLocation('Parking IUT')
            ->setCapacity($capacity)
            ->setPlacesRestantes($capacity)
            ->setStartsAt(new \DateTimeImmutable('+7 days'));
        $this->em->persist($event);
        $this->em->flush();

        $eventId = $event->getId();
        $output->writeln(sprintf(
            'Événement #%d créé (jauge=%d). Connexion de %d utilisateurs...',
            $eventId,
            $capacity,
            $parallelUsers,
        ));

        $tokens = [];
        foreach ($users as $user) {
            $ch = curl_init($baseUrl.'/api/login');
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_POSTFIELDS => json_encode(
                    ['email' => $user->getEmail(), 'password' => 'password'],
                    JSON_THROW_ON_ERROR,
                ),
                CURLOPT_RETURNTRANSFER => true,
            ]);
            $body = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $data = json_decode((string) $body, true);
            if (200 !== $code || empty($data['token'])) {
                throw new \RuntimeException(sprintf('Échec login pour %s (HTTP %d)', $user->getEmail(), $code));
            }
            $tokens[$user->getEmail()] = $data['token'];
        }

        // Lancement simultané de 10 POST /api/registrations via curl_multi
        $mh = curl_multi_init();
        $handles = [];
        $payload = json_encode(['event' => '/api/events/'.$eventId], JSON_THROW_ON_ERROR);

        foreach ($tokens as $email => $token) {
            $ch = curl_init($baseUrl.'/api/registrations');
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/ld+json',
                    'Authorization: Bearer '.$token,
                ],
                CURLOPT_POSTFIELDS => $payload,
                CURLOPT_RETURNTRANSFER => true,
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[$email] = $ch;
        }

        do {
            $status = curl_multi_exec($mh, $active);
            if ($active) {
                curl_multi_select($mh);
            }
        } while ($active && \CURLM_OK === $status);

        $created = 0;
        $rejected = 0;
        $errors = 0;

        foreach ($handles as $email => $ch) {
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $response = (string) curl_multi_getcontent($ch);
            $json = json_decode($response, true);
            $detail = $json['detail'] ?? ($json['statut'] ?? $response);

            if (201 === $httpCode) {
                ++$created;
            } elseif (400 === $httpCode) {
                ++$rejected;
            } else {
                ++$errors;
            }

            $output->writeln(sprintf('  %-35s -> HTTP %d (%s)', $email, $httpCode, $detail));
            curl_multi_remove_handle($mh, $ch);
        }
        curl_multi_close($mh);

        $this->em->clear();
        $dbCount = $this->em->getRepository(Registration::class)->count(['event' => $eventId]);
        $refreshedEvent = $this->em->find(Event::class, $eventId);
        $placesRestantes = $refreshedEvent?->getPlacesRestantes();

        $output->writeln(sprintf(
            "\nRésultat : 201=%d, 400=%d, autres=%d | Inscrits en base=%d | placesRestantes=%s",
            $created,
            $rejected,
            $errors,
            $dbCount,
            var_export($placesRestantes, true),
        ));

        if ($refreshedEvent) {
            $this->em->remove($refreshedEvent);
        }
        foreach ($users as $user) {
            $managedUser = $this->em->getRepository(User::class)->findOneBy(['email' => $user->getEmail()]);
            if ($managedUser) {
                $this->em->remove($managedUser);
            }
        }
        $this->em->flush();

        if (
            $created !== $capacity
            || $rejected !== ($parallelUsers - $capacity)
            || 0 !== $errors
            || $dbCount !== $capacity
            || 0 !== $placesRestantes
        ) {
            $output->writeln('<error>ÉCHEC : la jauge n\'a pas été respectée sous concurrence.</error>');

            return Command::FAILURE;
        }

        $output->writeln(sprintf(
            '<info>SUCCÈS : exactement %d inscrits sur %d requêtes simultanées !</info>',
            $capacity,
            $parallelUsers,
        ));

        return Command::SUCCESS;
    }
}
