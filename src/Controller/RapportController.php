<?php

namespace App\Controller;

use App\Repository\CategoryRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class RapportController extends AbstractController
{
    /** Rapport de stock : magasin, comptabilité et direction (l'administration en hérite). */
    #[Route('/rapport', name: 'app_rapport')]
    #[IsGranted(new Expression("is_granted('ROLE_STOCK') or is_granted('ROLE_COMPTA') or is_granted('ROLE_DG')"))]
    public function index(CategoryRepository $categoryRepository): Response
    {
        // On récupère toutes les catégories
        $categories = $categoryRepository->findAll();

        return $this->render('rapport/stock.html.twig', [
            'controller_name' => 'RapportController',
            'categories'      => $categories,
        ]);
    }
}