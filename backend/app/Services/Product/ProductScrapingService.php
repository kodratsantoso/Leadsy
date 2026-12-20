<?php

namespace App\Services\Product;

use App\Models\Product;
use App\Models\ProductScrapeRun;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Exception;

class ProductScrapingService
{
    /**
     * Run a scrape job for a product's configured website.
     * 
     * @param Product $product
     * @param int|null $userId
     * @return ProductScrapeRun
     * @throws Exception
     */
    public function scrapeProductWebsite(Product $product, ?int $userId = null): ProductScrapeRun
    {
        if (empty($product->website_url)) {
            throw new Exception("Product does not have a configured website URL to scrape.");
        }

        $run = ProductScrapeRun::create([
            'product_id' => $product->id,
            'source_url' => $product->website_url,
            'status' => 'running',
            'created_by' => $userId,
        ]);

        try {
            $targetUrl = trim($product->website_url);
            if (!preg_match('#^https?://#i', $targetUrl)) {
                $targetUrl = 'https://' . $targetUrl;
            }

            $response = Http::timeout(15)
                ->connectTimeout(5)
                ->withHeaders([
                    'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
                    'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                    'Accept-Language' => 'en-US,en;q=0.9,id;q=0.8',
                ])
                ->get($targetUrl);

            $html = $response->successful() ? $response->body() : '';
            $cleanedText = $html !== '' ? $this->cleanHtmlToText($html) : '';
            $title = $html !== '' ? $this->extractTitle($html) : null;

            // Fallback to Jina Reader for JS-rendered SPAs or bot-protected pages
            if (strlen($cleanedText) < 150) {
                $readerResponse = Http::timeout(15)
                    ->connectTimeout(5)
                    ->withHeaders([
                        'Accept' => 'text/plain',
                        'User-Agent' => 'LeadsyProductProfiler/1.0',
                    ])
                    ->get('https://r.jina.ai/' . $targetUrl);

                if ($readerResponse->successful() && strlen(trim($readerResponse->body())) > strlen($cleanedText)) {
                    $cleanedText = mb_substr(trim($readerResponse->body()), 0, 20000);
                } elseif (!$response->successful()) {
                    throw new Exception("HTTP request failed with status: " . $response->status());
                }
            }

            $run->update([
                'status' => 'success',
                'raw_html_text' => mb_substr($html, 0, 250000),
                'cleaned_text' => $cleanedText,
                'scraped_at' => now(),
                'scrape_summary_json' => [
                    'length' => strlen($cleanedText),
                    'title' => $title,
                ],
            ]);

        } catch (Exception $e) {
            Log::error("Product scrape failed: " . $e->getMessage());
            $run->update([
                'status' => 'failed',
                'error_message' => $e->getMessage(),
            ]);
            throw $e;
        }

        return $run;
    }

    private function cleanHtmlToText(string $html): string
    {
        // Strip out scripts and styles
        $html = preg_replace('/<script\b[^>]*>(.*?)<\/script>/is', '', $html);
        $html = preg_replace('/<style\b[^>]*>(.*?)<\/style>/is', '', $html);
        
        // Strip tags
        $text = strip_tags($html);
        
        // Collapse multiple whitespace
        $text = preg_replace('/\s+/', ' ', $text);
        
        return trim($text);
    }

    private function extractTitle(string $html): ?string
    {
        if (preg_match('/<title[^>]*>(.*?)<\/title>/is', $html, $matches)) {
            return trim($matches[1]);
        }
        return null;
    }
}
