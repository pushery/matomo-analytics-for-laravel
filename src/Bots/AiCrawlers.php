<?php

declare(strict_types=1);

namespace MatomoAnalytics\Bots;

/**
 * Well-known AI / LLM crawler User-Agent tokens, matched case-insensitively as
 * substrings. Generated from upstream catalogs (ai.robots.txt + optionally
 * Cloudflare Radar) by the bot-sync tooling — regenerate rather than editing by hand.
 */
final class AiCrawlers
{
    /**
     * @var list<string>
     */
    public const array TOKENS = [
        'A1-User', 'AcurrateBrandScan', 'AddSearchBot', 'AgentDataBot', 'AgentTimes',
        'AI2Bot', 'AI2Bot-DeepResearchEval', 'Ai2Bot-Dolma', 'aiHitBot', 'AioryBot-User',
        'AIStoreShopperCheck', 'AIWebIndex', 'amazon-kendra', 'amazon-QBusiness', 'Amazonbot',
        'AmazonBuyForMe', 'Ameen', 'Amzn-SearchBot', 'Amzn-User', 'Andibot',
        'Anomura', 'anthropic-ai', 'AnySearchUser', 'ApifyBot', 'ApifyWebsiteContentCrawler',
        'Appearance', 'Applebot', 'Applebot-Extended', 'Aranet-SearchBot', 'Asura',
        'atlassian-bot', 'Atticus', 'Authentive', 'AutoPasha', 'Awario',
        'AwarioSmartBot', 'Axler', 'AzureAI-SearchBot', 'bedrockbot', 'Belby',
        'bigsur.ai', 'BixelBot', 'BlasterBot', 'BorderxBot', 'BotAppetitBot',
        'Brandwatch', 'Bravebot', 'BreezaroBot', 'Brightbot', 'Browserbase',
        'BuddyBot', 'BusyBee.Day', 'Bytespider', 'CaraOne', 'CatalogBot',
        'CCBot', 'Cerebro', 'Channel3Bot', 'ChatGLM-Spider', 'ChatGPT-User',
        'CheckAnySiteBot', 'CiteWorthBot', 'ClapHereBot', 'Claude', 'Claude-Agent',
        'Claude-Code', 'Claude-SearchBot', 'Claude-User', 'Claude-Web', 'ClaudeBot',
        'CledaraBot', 'ClirCymruBot', 'CloudbizAgent', 'Cloudflare-AutoRAG', 'CloudflareBrowserRenderingCrawler',
        'Cloudsurf', 'CloudVertexBot', 'CMbot', 'CodeBot', 'Codex',
        'cohere-ai', 'cohere-training-data-crawler', 'ContentMonkBot', 'Contrie', 'Cotoyogi',
        'CragCrawler', 'Crawl4AI', 'Crawlspace', 'Cronjob.de', 'Cursor',
        'CyvoreBot', 'DataEnricher', 'DeepSeek', 'DeepSeekBot', 'DeepSpiderBot',
        'Devin', 'Dibs', 'Diffbot', 'Diffbot-User', 'DoubaoBot',
        'DuckAssistBot', 'EchoboxBot', 'ecom-bot', 'eFixBot', 'Element451Bot',
        'ElevenlabsBot', 'ElevenlabsCrawler', 'Enivei-User', 'Epochal-User', 'ERNIEBot',
        'Errand', 'ETPSitesPreview', 'ExaBot', 'ExaSearchBot', 'ExaUser',
        'ExaUser-Images', 'FacebookBot', 'facebookexternalhit', 'FactFiefCaptureBot', 'Factset_spyderbot',
        'FaiBot', 'FamilyRumpus', 'FeasaBot', 'FirecrawlAgent', 'FishBot',
        'FlockWP', 'ForegroundBot', 'Forerunner', 'foureff', 'FriendlyCrawler',
        'Functionize', 'FyndAgent', 'GeistHaus-PageFetcher', 'Gemini-Deep-Research', 'GemmetricBot',
        'GeneralRetrievalBot', 'GoodForBotsBot', 'Google-Agent', 'Google-CloudVertexBot', 'Google-Extended',
        'Google-Firebase', 'Google-Gemini-CLI', 'Google-GeminiNotebook', 'Google-NotebookLM', 'GoogleAgent-Mariner',
        'GoogleAgent-URLContext', 'GoogleOther', 'GoogleOther-Image', 'GoogleOther-Video', 'GPTBot',
        'GrokAppAndroid', 'GrokBot', 'Haiku-SearchBot', 'HarkBot', 'HatchFeed',
        'HavenBot', 'hecBot', 'Helix', 'HenkBot', 'HIFIBot',
        'HostingMeBot', 'Hunyuan', 'Hyperbrowser', 'iAskBot', 'iaskspider',
        'IbouBot', 'ICC-Crawler', 'ImagesiftBot', 'imageSpider', 'img2dataset',
        'ImonuBot', 'InspiMarkBot', 'InstaClaw', 'InstantAIGuruBot', 'Instapaper',
        'Instinct', 'IsonAI-User', 'ISSCyberRiskCrawler', 'Iztok', 'jobbot',
        'kagi-fetcher', 'Keenable-User', 'KeenableBot', 'Kernel', 'Kimi-Agent',
        'Kimi-SearchBot', 'Kimi-User', 'KimiBot', 'KittenProxy', 'KlaviyoAIBot',
        'Komerza', 'KunatoCrawler', 'KyxstartBot', 'laion-huggingface-processor', 'LAIONDownloader',
        'LeaseVelocityStudio', 'LeeMatulisAgent', 'Lightpanda', 'Lijstje.nl', 'Liner-User',
        'LinerBot', 'Linkup-User', 'LinkupBot', 'LoamierBot', 'Manus-User',
        'MarketPageCapture', 'MentuBot', 'Meta-ExternalAgent', 'Meta-ExternalFetcher', 'Meta-ExternalTest',
        'meta-webindexer', 'MiltenBot', 'MiniMaxAgent', 'MistralAI-Index', 'MistralAI-Training',
        'MistralAI-User', 'Modus', 'MoonshotBot', 'Mozilla-Tabstack', 'MrPennyworthShopper',
        'MrScraper', 'MyCentralAIScraperBot', 'MyMediaBoostBot', 'mySites.guru', 'NagetBot',
        'Navu', 'nbot', 'newsai', 'NippanAgent', 'NotebookLM',
        'NovaAct', 'OAI-AdsBot', 'OAI-SearchBot', 'OAV.io-User', 'ObjektoBot',
        'omgili', 'Omgilibot', 'opencode', 'Origami-Agent', 'PanguBot',
        'Panscient', 'panscient.com', 'PeristyleBot', 'Perplexity-User', 'PerplexityBot',
        'PetalBot', 'PhindBot', 'PintroAI', 'PlantherBrowser', 'Poggio-Citations',
        'PreferlyBot', 'PrimafonteBot', 'PrompsitCrawler', 'PullsyBrandBot', 'pww-bot',
        'pww-bot-platform-canary', 'QAtechBot', 'qodercli', 'QualifiedBot', 'Querit-SearchBot',
        'QueritBot', 'QuillBot', 'quillbot.com', 'QwenBot', 'RecordsLabsIngestion',
        'Reflectionbot', 'Remode', 'Retool', 'Riggle', 'RightBlogger',
        'RiverBot', 'RyeBot', 'SapidusBot', 'SBIntuitionsBot', 'ScavoBot',
        'ScoopFeedBot', 'ScoutyBot', 'ScovantBot', 'Scrapy', 'ScryBot',
        'SecondSource', 'SemrushBot-OCOB', 'SemrushBot-SWA', 'SepnIA-Conector', 'Shap-User',
        'ShapBot', 'Silvestro', 'SimpleClosure', 'Sisy', 'slopsearch',
        'Soho-User', 'Spec27', 'SpecStream', 'Supercurve-Crawler', 'TavilyBot',
        'TerraCotta', 'TestOptim', 'Thinkbot', 'TikTokSpider', 'Timpibot',
        'Tiresias', 'TongyiBot', 'Trae', 'TwinAgent', 'UnGovr',
        'UPIFY', 'UseAI', 'VelenPublicWebCrawler', 'VerticaleBot', 'WappalyzerBot',
        'WARDBot', 'WebredaxImageBot', 'Webzio-Extended', 'Willow', 'wpbot',
        'WRTNBot', 'xAI-Grok', 'YandexAdditional', 'YandexAdditionalBot', 'YiBot',
        'YiyanBot', 'YouBot', 'ZaltricChecker', 'ZamenPriceBot', 'ZanistaBot',
        'ZipchatBot',
    ];
}
