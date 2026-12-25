<?php

declare(strict_types=1);

namespace App\Controller;

use App\Setup\Doctor;
use App\Storage\ProjectStore;
use App\Storage\TicketStore;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class HomeController extends AbstractController
{
    #[Route('/', name: 'home', methods: ['GET'])]
    public function __invoke(ProjectStore $projects, TicketStore $tickets, Doctor $doctor): Response
    {
        return $this->render('home.html.twig', ['projects' => $projects->all(), 'ticket' => $tickets->lastWorkedOn(), 'ready' => $doctor->look()]);
    }
}
