<?php

namespace App\Controller;

use App\Service\BoibAnunciosService;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Component\DomCrawler\Crawler;

#[Route('/boib')]
#[IsGranted('ROLE_USER')]
class BoibController extends AbstractController
{
    public function __construct(
        private HttpClientInterface $httpClient,
        private LoggerInterface $logger,
    ) {
    }

    #[Route('/', name: 'app_boib_index', methods: ['GET', 'POST'])]
    public function index(Request $request): Response
    {
        $xmlContent = null;
        $error = null;
        $buscando = false;
        $debug = [];
        $resultados = [];
        

        // Cargar automáticamente los boletines al entrar (últimos 16)
        $buscando = true;
        $debug[] = 'Cargando boletines automáticamente';
            
            try {
                // URL del feed RSS del BOIB (en español)
                $rssUrl = 'https://www.caib.es/eboibfront/indexrss.do?lang=es';
                $debug[] = 'URL: ' . $rssUrl;
                
                $response = $this->httpClient->request('GET', $rssUrl, [
                    'timeout' => 15,
                    'headers' => [
                        'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
                        'Accept' => 'application/rss+xml, application/xml, text/xml',
                    ],
                ]);

                $statusCode = $response->getStatusCode();
                $debug[] = 'Código de estado HTTP: ' . $statusCode;
                
                if ($statusCode === 200) {
                    $xmlContent = $response->getContent();
                    $debug[] = 'Contenido descargado. Tamaño: ' . strlen($xmlContent) . ' bytes';
                    
                    // Verificar que el contenido no esté vacío
                    if (empty(trim($xmlContent))) {
                        $error = 'El feed RSS está vacío';
                        $debug[] = 'ERROR: El contenido está vacío';
                    } else {
                        $debug[] = 'XML válido, primeros 100 caracteres: ' . substr($xmlContent, 0, 100);
                        
                        // Parsear el XML y extraer los items
                        try {
                            $crawler = new Crawler($xmlContent);
                            $items = $crawler->filter('item');
                            $debug[] = 'Items encontrados: ' . $items->count();
                            
                            $itemsData = [];
                            $contador = 0;
                            $limite = 16; // Limitar a los últimos 16 boletines
                            
                            foreach ($items as $itemNode) {
                                // Limitar a los primeros 16 boletines
                                if ($contador >= $limite) {
                                    break;
                                }
                                $contador++;
                                $itemCrawler = new Crawler($itemNode);
                                
                                $title = $itemCrawler->filter('title')->count() > 0 ? trim($itemCrawler->filter('title')->text()) : '';
                                $link = $itemCrawler->filter('link')->count() > 0 ? trim($itemCrawler->filter('link')->text()) : '';
                                $pubDate = $itemCrawler->filter('pubDate')->count() > 0 ? trim($itemCrawler->filter('pubDate')->text()) : '';
                                $dcDate = $itemCrawler->filter('dc\\:date')->count() > 0 ? trim($itemCrawler->filter('dc\\:date')->text()) : '';
                                
                                // Extraer el último número del link
                                // Ejemplo: https://www.caib.es/eboibfront/es/2026/12210 -> 12210
                                $ultimoNumero = null;
                                if ($link && preg_match('/\/(\d+)$/', $link, $matches)) {
                                    $ultimoNumero = $matches[1];
                                }
                                
                                // Extraer número del boletín del título
                                // Ejemplo: "BOIB Núm 001/2026" -> 1
                                $numeroBoletin = null;
                                if ($title && preg_match('/Núm\s+(\d+)\//i', $title, $matches)) {
                                    $numeroBoletin = (int)$matches[1];
                                }
                                
                                // Extraer año del link
                                // Ejemplo: https://www.caib.es/eboibfront/es/2026/12210 -> 2026
                                $ano = null;
                                if ($link && preg_match('/\/(\d{4})\/\d+$/', $link, $matches)) {
                                    $ano = (int)$matches[1];
                                }
                                
                                // Construir URL del sumario
                                // Formato: http://caib.es/eboibfront/pdf/es/{año}/{número_boletín}/sumari/{último_número}
                                $urlSumario = null;
                                if ($ano && $numeroBoletin && $ultimoNumero) {
                                    $urlSumario = sprintf(
                                        'http://caib.es/eboibfront/pdf/es/%d/%d/sumari/%s',
                                        $ano,
                                        $numeroBoletin,
                                        $ultimoNumero
                                    );
                                }
                                
                                // Procesar fecha
                                $fecha = null;
                                $fechaFormateada = '';
                                if ($dcDate) {
                                    try {
                                        $fechaObj = new \DateTime($dcDate);
                                        $fecha = $fechaObj->format('Y-m-d');
                                        $fechaFormateada = $fechaObj->format('d/m/Y');
                                    } catch (\Exception $e) {
                                        // Intentar con pubDate
                                        if ($pubDate) {
                                            $timestamp = strtotime($pubDate);
                                            if ($timestamp) {
                                                $fecha = date('Y-m-d', $timestamp);
                                                $fechaFormateada = date('d/m/Y', $timestamp);
                                            }
                                        }
                                    }
                                } elseif ($pubDate) {
                                    $timestamp = strtotime($pubDate);
                                    if ($timestamp) {
                                        $fecha = date('Y-m-d', $timestamp);
                                        $fechaFormateada = date('d/m/Y', $timestamp);
                                    }
                                }
                                
                                $itemsData[] = [
                                    'titulo' => $title,
                                    'link' => $link,
                                    'fecha' => $fecha,
                                    'fechaFormateada' => $fechaFormateada,
                                    'pubDate' => $pubDate,
                                    'urlSumario' => $urlSumario,
                                    'numeroBoletin' => $numeroBoletin,
                                    'ano' => $ano,
                                    'id' => $ultimoNumero,
                                ];
                            }
                            
                            $xmlContent = null; // Ya no necesitamos el XML crudo
                            $resultados = $itemsData;
                            
                        } catch (\Exception $e) {
                            $error = 'Error al parsear el XML: ' . $e->getMessage();
                            $debug[] = 'ERROR al parsear: ' . $e->getMessage();
                        }
                    }
                } else {
                    $error = 'Error al acceder al feed RSS. Código de estado: ' . $statusCode;
                    $debug[] = 'ERROR: Código de estado no es 200';
                }
            } catch (\Exception $e) {
                $error = 'Error al buscar en el BOIB: ' . $e->getMessage() . ' (Tipo: ' . get_class($e) . ')';
                $debug[] = 'EXCEPCIÓN: ' . $e->getMessage();
                $debug[] = 'Trace: ' . $e->getTraceAsString();
            }

        // Si hay XML, asegurarse de que se pasa como string
        if ($xmlContent !== null) {
            $xmlContent = (string) $xmlContent;
        }

        return $this->render('boib/index.html.twig', [
            'xmlContent' => $xmlContent,
            'resultados' => $resultados ?? [],
            'error' => $error,
            'buscando' => $buscando,
            'debug' => $debug,
        ]);
    }

    #[Route('/consultar/{ano}/{id}', name: 'app_boib_consultar', requirements: ['ano' => '\d{4}', 'id' => '\d{1,9}'], methods: ['GET'])]
    public function consultar(int $ano, int $id, BoibAnunciosService $boibAnuncios): JsonResponse
    {
        try {
            return new JsonResponse(['success' => true] + $boibAnuncios->anunciosDePolicia($ano, $id));
        } catch (\Throwable $e) {
            $this->logger->error('No se pudo consultar el BOIB', ['ano' => $ano, 'id' => $id, 'exception' => $e]);

            return new JsonResponse([
                'success' => false,
                'error' => 'No se ha podido consultar este boletín en la web del BOIB. Inténtalo de nuevo en unos minutos.',
            ], 502);
        }
    }
}
