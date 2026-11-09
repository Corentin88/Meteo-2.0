<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class PwaController extends AbstractController
{
    #[Route('/offline', name: 'pwa_offline', methods: ['GET'])]
    public function offline(): Response
    {
        return $this->render('pwa/offline.html.twig');
    }
}
