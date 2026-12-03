SET FOREIGN_KEY_CHECKS=0;

-- CreateEnum

-- CreateEnum

-- CreateEnum

-- CreateTable
CREATE TABLE `AdminUser` (
    `id` VARCHAR(191) NOT NULL,
    `email` VARCHAR(191) NOT NULL,
    `name` LONGTEXT NOT NULL,
    `passwordHash` LONGTEXT NOT NULL,
    `role` VARCHAR(32) NOT NULL DEFAULT 'EDITOR',
    `active` TINYINT(1) NOT NULL DEFAULT true,
    `createdAt` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt` DATETIME(3) NOT NULL,

    CONSTRAINT `AdminUser_pkey` PRIMARY KEY (`id`)
);

-- CreateTable
CREATE TABLE `Author` (
    `id` VARCHAR(191) NOT NULL,
    `name` LONGTEXT NOT NULL,
    `slug` VARCHAR(191) NOT NULL,
    `bio` LONGTEXT NOT NULL DEFAULT '',
    `image` LONGTEXT,
    `jobTitle` LONGTEXT,
    `credentials` LONGTEXT,
    `expertise` JSON,
    `socialLinks` JSON NOT NULL DEFAULT '{}',
    `type` LONGTEXT NOT NULL DEFAULT 'Editorial',

    CONSTRAINT `Author_pkey` PRIMARY KEY (`id`)
);

-- CreateTable
CREATE TABLE `Product` (
    `research` JSON NOT NULL DEFAULT '{}',
    `id` VARCHAR(191) NOT NULL,
    `title` LONGTEXT NOT NULL,
    `slug` VARCHAR(191) NOT NULL,
    `sku` VARCHAR(191),
    `brandId` VARCHAR(191),
    `valueNotes` LONGTEXT NOT NULL DEFAULT '',
    `specifications` LONGTEXT NOT NULL DEFAULT '',
    `priceTier` LONGTEXT NOT NULL DEFAULT '',
    `popularitySignal` LONGTEXT NOT NULL DEFAULT '',
    `commercialIntent` LONGTEXT NOT NULL DEFAULT '',
    `keywordDemand` LONGTEXT NOT NULL DEFAULT '',
    `productPriority` LONGTEXT NOT NULL DEFAULT '',
    `editorialSummary` LONGTEXT NOT NULL DEFAULT '',
    `ourTake` LONGTEXT NOT NULL DEFAULT '',
    `keywords` JSON,
    `ratingVerified` TINYINT(1) NOT NULL DEFAULT false,
    `shortDescription` LONGTEXT NOT NULL DEFAULT '',
    `description` LONGTEXT NOT NULL DEFAULT '',
    `features` JSON,
    `pros` JSON,
    `cons` JSON,
    `bestFor` LONGTEXT NOT NULL DEFAULT '',
    `notIdealFor` LONGTEXT NOT NULL DEFAULT '',
    `mainImage` LONGTEXT NOT NULL DEFAULT '/images/product-harness.svg',
    `imageAlt` LONGTEXT NOT NULL DEFAULT '',
    `price` DECIMAL(10,2),
    `oldPrice` DECIMAL(10,2),
    `currency` LONGTEXT NOT NULL DEFAULT 'USD',
    `rating` DOUBLE,
    `reviewCount` INT,
    `badge` LONGTEXT,
    `featured` TINYINT(1) NOT NULL DEFAULT false,
    `status` VARCHAR(32) NOT NULL DEFAULT 'DRAFT',
    `source` LONGTEXT NOT NULL DEFAULT 'MANUAL',
    `amazonTitleManaged` TINYINT(1) NOT NULL DEFAULT false,
    `amazonAsin` VARCHAR(191),
    `amazonMarketplace` LONGTEXT,
    `amazonProductUrl` LONGTEXT,
    `amazonAffiliateUrl` LONGTEXT,
    `amazonCategory` LONGTEXT,
    `amazonCommissionRate` DOUBLE,
    `estimatedCommissionPerSale` DECIMAL(12,4),
    `amazonCommissionSource` LONGTEXT,
    `amazonLastSyncAt` DATETIME(3),
    `amazonExpiresAt` DATETIME(3),
    `amazonSyncStatus` LONGTEXT,
    `amazonAvailability` LONGTEXT,
    `amazonBrandName` LONGTEXT,
    `amazonOpportunityScore` DOUBLE,
    `amazonManagedFields` JSON NOT NULL,
    `affiliateClicks` INT,
    `outboundCtr` DOUBLE,
    `observedConversionRate` DOUBLE,
    `observedEarnings` DECIMAL(14,4),
    `earningsPerClick` DECIMAL(14,6),
    `performanceSource` LONGTEXT,
    `performanceMeasuredAt` DATETIME(3),
    `performanceWindowStart` DATETIME(3),
    `performanceWindowEnd` DATETIME(3),
    `merchant` LONGTEXT NOT NULL DEFAULT 'Amazon',
    `affiliateUrl` LONGTEXT NOT NULL,
    `buttonText` LONGTEXT NOT NULL DEFAULT 'Shop Now',
    `openNewTab` TINYINT(1) NOT NULL DEFAULT true,
    `trackClicks` TINYINT(1) NOT NULL DEFAULT true,
    `affiliateDisclosure` LONGTEXT NOT NULL DEFAULT '',
    `isDemo` TINYINT(1) NOT NULL DEFAULT false,
    `publishedAt` DATETIME(3),
    `createdAt` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt` DATETIME(3) NOT NULL,
    `seo` JSON NOT NULL DEFAULT '{}',
    `aeo` JSON NOT NULL DEFAULT '{}',

    CONSTRAINT `Product_pkey` PRIMARY KEY (`id`)
);

-- CreateTable
CREATE TABLE `ProductImage` (
    `id` VARCHAR(191) NOT NULL,
    `productId` VARCHAR(191) NOT NULL,
    `url` VARCHAR(191) NOT NULL,
    `alt` LONGTEXT NOT NULL,
    `order` INT NOT NULL DEFAULT 0,

    CONSTRAINT `ProductImage_pkey` PRIMARY KEY (`id`)
);

-- CreateTable
CREATE TABLE `ProductRelation` (
    `fromId` VARCHAR(191) NOT NULL,
    `toId` VARCHAR(191) NOT NULL,

    CONSTRAINT `ProductRelation_pkey` PRIMARY KEY (`fromId`,`toId`)
);

-- CreateTable
CREATE TABLE `Category` (
    `id` VARCHAR(191) NOT NULL,
    `name` LONGTEXT NOT NULL,
    `slug` VARCHAR(191) NOT NULL,
    `path` VARCHAR(191) NOT NULL,
    `parentId` VARCHAR(191),
    `image` LONGTEXT NOT NULL DEFAULT '/images/product-harness.svg',
    `icon` LONGTEXT NOT NULL DEFAULT 'paw',
    `intro` LONGTEXT NOT NULL DEFAULT '',
    `body` LONGTEXT NOT NULL DEFAULT '',
    `featured` TINYINT(1) NOT NULL DEFAULT false,
    `status` VARCHAR(32) NOT NULL DEFAULT 'DRAFT',
    `order` INT NOT NULL DEFAULT 0,
    `seo` JSON NOT NULL DEFAULT '{}',
    `aeo` JSON NOT NULL DEFAULT '{}',
    `updatedAt` DATETIME(3) NOT NULL,

    CONSTRAINT `Category_pkey` PRIMARY KEY (`id`)
);

-- CreateTable
CREATE TABLE `ProductCategory` (
    `productId` VARCHAR(191) NOT NULL,
    `categoryId` VARCHAR(191) NOT NULL,
    `primary` TINYINT(1) NOT NULL DEFAULT false,

    CONSTRAINT `ProductCategory_pkey` PRIMARY KEY (`productId`,`categoryId`)
);

-- CreateTable
CREATE TABLE `Brand` (
    `id` VARCHAR(191) NOT NULL,
    `name` LONGTEXT NOT NULL,
    `slug` VARCHAR(191) NOT NULL,
    `logo` LONGTEXT,
    `description` LONGTEXT NOT NULL DEFAULT '',
    `body` LONGTEXT NOT NULL DEFAULT '',
    `featured` TINYINT(1) NOT NULL DEFAULT false,
    `status` VARCHAR(32) NOT NULL DEFAULT 'DRAFT',
    `seo` JSON NOT NULL DEFAULT '{}',
    `aeo` JSON NOT NULL DEFAULT '{}',
    `updatedAt` DATETIME(3) NOT NULL,

    CONSTRAINT `Brand_pkey` PRIMARY KEY (`id`)
);

-- CreateTable
CREATE TABLE `Content` (
    `production` JSON NOT NULL DEFAULT '{}',
    `id` VARCHAR(191) NOT NULL,
    `clusterId` VARCHAR(191),
    `reviewMethod` LONGTEXT NOT NULL DEFAULT 'Editorial Research',
    `type` VARCHAR(32) NOT NULL,
    `title` LONGTEXT NOT NULL,
    `slug` VARCHAR(191) NOT NULL,
    `species` LONGTEXT NOT NULL DEFAULT 'dogs',
    `excerpt` LONGTEXT NOT NULL DEFAULT '',
    `image` LONGTEXT,
    `imageAlt` LONGTEXT NOT NULL DEFAULT '',
    `blocks` JSON NOT NULL DEFAULT '[]',
    `specialized` JSON NOT NULL DEFAULT '{}',
    `seo` JSON NOT NULL DEFAULT '{}',
    `aeo` JSON NOT NULL DEFAULT '{}',
    `tags` JSON,
    `authorId` VARCHAR(191),
    `reviewerId` VARCHAR(191),
    `reviewedAt` DATETIME(3),
    `emergencyWarning` LONGTEXT NOT NULL DEFAULT '',
    `disclaimer` LONGTEXT NOT NULL DEFAULT '',
    `status` VARCHAR(32) NOT NULL DEFAULT 'DRAFT',
    `publishedAt` DATETIME(3),
    `createdAt` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt` DATETIME(3) NOT NULL,

    CONSTRAINT `Content_pkey` PRIMARY KEY (`id`)
);

-- CreateTable
CREATE TABLE `ContentProduct` (
    `contentId` VARCHAR(191) NOT NULL,
    `productId` VARCHAR(191) NOT NULL,
    `label` LONGTEXT NOT NULL DEFAULT '',
    `reason` LONGTEXT NOT NULL DEFAULT '',
    `order` INT NOT NULL DEFAULT 0,

    CONSTRAINT `ContentProduct_pkey` PRIMARY KEY (`contentId`,`productId`)
);

-- CreateTable
CREATE TABLE `ContentCategory` (
    `contentId` VARCHAR(191) NOT NULL,
    `categoryId` VARCHAR(191) NOT NULL,

    CONSTRAINT `ContentCategory_pkey` PRIMARY KEY (`contentId`,`categoryId`)
);

-- CreateTable
CREATE TABLE `RelatedContent` (
    `fromId` VARCHAR(191) NOT NULL,
    `toId` VARCHAR(191) NOT NULL,

    CONSTRAINT `RelatedContent_pkey` PRIMARY KEY (`fromId`,`toId`)
);

-- CreateTable
CREATE TABLE `FAQItem` (
    `id` VARCHAR(191) NOT NULL,
    `contentId` VARCHAR(191) NOT NULL,
    `question` LONGTEXT NOT NULL,
    `answer` LONGTEXT NOT NULL,
    `order` INT NOT NULL DEFAULT 0,

    CONSTRAINT `FAQItem_pkey` PRIMARY KEY (`id`)
);

-- CreateTable
CREATE TABLE `SourceReference` (
    `id` VARCHAR(191) NOT NULL,
    `contentId` VARCHAR(191) NOT NULL,
    `title` LONGTEXT NOT NULL,
    `url` VARCHAR(191) NOT NULL,
    `accessedAt` DATETIME(3),

    CONSTRAINT `SourceReference_pkey` PRIMARY KEY (`id`)
);

-- CreateTable
CREATE TABLE `AffiliateClick` (
    `id` VARCHAR(191) NOT NULL,
    `productId` VARCHAR(191),
    `productTitle` LONGTEXT NOT NULL,
    `categoryNames` JSON,
    `brandName` LONGTEXT,
    `merchant` VARCHAR(191) NOT NULL,
    `contentId` VARCHAR(191),
    `contentTitle` LONGTEXT,
    `ctaText` LONGTEXT,
    `trackingLabel` LONGTEXT,
    `ctaPlacement` VARCHAR(191),
    `sourcePage` LONGTEXT,
    `referrer` LONGTEXT,
    `campaign` VARCHAR(191),
    `utmSource` VARCHAR(191),
    `utmMedium` VARCHAR(191),
    `utmCampaign` VARCHAR(191),
    `device` VARCHAR(191),
    `createdAt` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT `AffiliateClick_pkey` PRIMARY KEY (`id`)
);

-- CreateTable
CREATE TABLE `Media` (
    `id` VARCHAR(191) NOT NULL,
    `filename` LONGTEXT NOT NULL,
    `url` VARCHAR(191) NOT NULL,
    `storageKey` VARCHAR(191) NOT NULL,
    `mimeType` LONGTEXT NOT NULL,
    `alt` LONGTEXT NOT NULL DEFAULT '',
    `caption` LONGTEXT NOT NULL DEFAULT '',
    `title` LONGTEXT NOT NULL DEFAULT '',
    `width` INT NOT NULL,
    `height` INT NOT NULL,
    `bytes` INT NOT NULL,
    `createdAt` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT `Media_pkey` PRIMARY KEY (`id`)
);

-- CreateTable
CREATE TABLE `NavigationItem` (
    `id` VARCHAR(191) NOT NULL,
    `label` LONGTEXT NOT NULL,
    `href` LONGTEXT NOT NULL,
    `location` LONGTEXT NOT NULL DEFAULT 'header',
    `parentId` VARCHAR(191),
    `order` INT NOT NULL DEFAULT 0,
    `visible` TINYINT(1) NOT NULL DEFAULT true,
    `featured` TINYINT(1) NOT NULL DEFAULT false,

    CONSTRAINT `NavigationItem_pkey` PRIMARY KEY (`id`)
);

-- CreateTable
CREATE TABLE `SiteSetting` (
    `key` VARCHAR(191) NOT NULL,
    `value` JSON NOT NULL,
    `updatedAt` DATETIME(3) NOT NULL,

    CONSTRAINT `SiteSetting_pkey` PRIMARY KEY (`key`)
);

-- CreateTable
CREATE TABLE `AuditLog` (
    `id` VARCHAR(191) NOT NULL,
    `adminId` VARCHAR(191),
    `action` LONGTEXT NOT NULL,
    `entity` LONGTEXT NOT NULL,
    `entityId` VARCHAR(191),
    `detail` LONGTEXT,
    `createdAt` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT `AuditLog_pkey` PRIMARY KEY (`id`)
);

-- CreateTable
CREATE TABLE `RateLimit` (
    `key` VARCHAR(191) NOT NULL,
    `count` INT NOT NULL DEFAULT 1,
    `expiresAt` DATETIME(3) NOT NULL,

    CONSTRAINT `RateLimit_pkey` PRIMARY KEY (`key`)
);

-- CreateTable
CREATE TABLE `AmazonImportRule` (
    `id` VARCHAR(191) NOT NULL,
    `categoryId` VARCHAR(191) NOT NULL,
    `marketplace` VARCHAR(191) NOT NULL,
    `searchIndex` LONGTEXT NOT NULL DEFAULT 'PetSupplies',
    `browseNodeId` VARCHAR(191),
    `exactTerms` JSON,
    `excludedTerms` JSON,
    `fallbacks` JSON NOT NULL DEFAULT '[]',
    `commissionRate` DOUBLE,
    `commissionSource` LONGTEXT,
    `commissionVerifiedAt` DATETIME(3),
    `commissionValidUntil` DATETIME(3),
    `syncFields` JSON,
    `updatedAt` DATETIME(3) NOT NULL,

    CONSTRAINT `AmazonImportRule_pkey` PRIMARY KEY (`id`)
);

-- CreateTable
CREATE TABLE `AmazonSearchBatch` (
    `id` VARCHAR(191) NOT NULL,
    `adminId` VARCHAR(191) NOT NULL,
    `categoryId` VARCHAR(191) NOT NULL,
    `marketplace` VARCHAR(191) NOT NULL,
    `mock` TINYINT(1) NOT NULL,
    `query` JSON NOT NULL,
    `results` JSON NOT NULL,
    `createdAt` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `expiresAt` DATETIME(3) NOT NULL,

    CONSTRAINT `AmazonSearchBatch_pkey` PRIMARY KEY (`id`)
);

-- CreateTable
CREATE TABLE `AmazonExclusion` (
    `id` VARCHAR(191) NOT NULL,
    `categoryId` VARCHAR(191) NOT NULL,
    `asin` VARCHAR(191) NOT NULL,
    `marketplace` VARCHAR(191) NOT NULL,
    `createdAt` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT `AmazonExclusion_pkey` PRIMARY KEY (`id`)
);

-- CreateTable
CREATE TABLE `AmazonLog` (
    `id` VARCHAR(191) NOT NULL,
    `adminId` VARCHAR(191),
    `kind` VARCHAR(191) NOT NULL,
    `status` LONGTEXT NOT NULL,
    `message` LONGTEXT NOT NULL,
    `asin` LONGTEXT,
    `categoryId` VARCHAR(191),
    `marketplace` LONGTEXT,
    `createdAt` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT `AmazonLog_pkey` PRIMARY KEY (`id`)
);

-- CreateTable
CREATE TABLE `ContentCluster` (
    `planning` JSON NOT NULL DEFAULT '{}',
    `id` VARCHAR(191) NOT NULL,
    `name` LONGTEXT NOT NULL,
    `slug` VARCHAR(191) NOT NULL,
    `primaryTopic` LONGTEXT NOT NULL,
    `primaryKeyword` LONGTEXT NOT NULL DEFAULT '',
    `kind` VARCHAR(191) NOT NULL DEFAULT 'TOPIC',
    `demandEvidence` LONGTEXT NOT NULL DEFAULT '',
    `qualification` JSON NOT NULL DEFAULT '{}',
    `targets` JSON NOT NULL DEFAULT '{}',
    `status` VARCHAR(32) NOT NULL DEFAULT 'DRAFT',
    `pillarId` VARCHAR(191),
    `updatedAt` DATETIME(3) NOT NULL,

    CONSTRAINT `ContentCluster_pkey` PRIMARY KEY (`id`)
);

-- CreateTable
CREATE TABLE `ClusterProduct` (
    `clusterId` VARCHAR(191) NOT NULL,
    `productId` VARCHAR(191) NOT NULL,

    CONSTRAINT `ClusterProduct_pkey` PRIMARY KEY (`clusterId`,`productId`)
);

-- CreateTable
CREATE TABLE `ClusterCategory` (
    `clusterId` VARCHAR(191) NOT NULL,
    `categoryId` VARCHAR(191) NOT NULL,

    CONSTRAINT `ClusterCategory_pkey` PRIMARY KEY (`clusterId`,`categoryId`)
);

-- CreateTable
CREATE TABLE `EditorialRecord` (
    `id` VARCHAR(191) NOT NULL,
    `kind` VARCHAR(191) NOT NULL,
    `title` LONGTEXT NOT NULL,
    `data` JSON NOT NULL DEFAULT '{}',
    `updatedAt` DATETIME(3) NOT NULL,

    CONSTRAINT `EditorialRecord_pkey` PRIMARY KEY (`id`)
);

-- CreateTable
CREATE TABLE `EvidenceSource` (
    `publisher` LONGTEXT,
    `retrievedAt` DATETIME(3),
    `status` LONGTEXT,
    `id` VARCHAR(191) NOT NULL,
    `title` LONGTEXT NOT NULL,
    `url` VARCHAR(191) NOT NULL,
    `sourceType` VARCHAR(191) NOT NULL,
    `verifiedAt` DATETIME(3),
    `notes` LONGTEXT NOT NULL DEFAULT '',
    `createdAt` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT `EvidenceSource_pkey` PRIMARY KEY (`id`)
);

-- CreateTable
CREATE TABLE `ProductSpec` (
    `valueState` LONGTEXT,
    `stateReason` LONGTEXT,
    `resolvedBy` LONGTEXT,
    `resolvedAt` DATETIME(3),
    `id` VARCHAR(191) NOT NULL,
    `productId` VARCHAR(191) NOT NULL,
    `specKey` VARCHAR(191) NOT NULL,
    `specValue` JSON NOT NULL,
    `valueType` LONGTEXT NOT NULL,
    `unit` LONGTEXT,
    `sourceId` VARCHAR(191) NOT NULL,
    `verifiedAt` DATETIME(3) NOT NULL,
    `confidence` DOUBLE NOT NULL,
    `isVolatile` TINYINT(1) NOT NULL DEFAULT false,
    `validUntil` DATETIME(3),
    `decisionCritical` TINYINT(1) NOT NULL DEFAULT false,
    `conflictStatus` LONGTEXT NOT NULL DEFAULT 'NONE',
    `conflictNotes` LONGTEXT NOT NULL DEFAULT '',
    `resolution` LONGTEXT NOT NULL DEFAULT 'UNRESOLVED',
    `createdAt` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT `ProductSpec_pkey` PRIMARY KEY (`id`)
);

-- CreateTable
CREATE TABLE `UseCase` (
    `decisionModel` JSON,
    `id` VARCHAR(191) NOT NULL,
    `name` LONGTEXT NOT NULL,
    `slug` VARCHAR(191) NOT NULL,
    `requirements` JSON NOT NULL DEFAULT '[]',
    `exclusions` JSON NOT NULL DEFAULT '[]',
    `methodVersion` VARCHAR(191) NOT NULL,

    CONSTRAINT `UseCase_pkey` PRIMARY KEY (`id`)
);

-- CreateTable
CREATE TABLE `ProductUseCaseScore` (
    `id` VARCHAR(191) NOT NULL,
    `productId` VARCHAR(191) NOT NULL,
    `useCaseId` VARCHAR(191) NOT NULL,
    `score` DOUBLE,
    `eligibilityStatus` LONGTEXT NOT NULL,
    `reasons` JSON NOT NULL,
    `evidence` JSON NOT NULL,
    `methodVersion` VARCHAR(191) NOT NULL,
    `calculatedAt` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT `ProductUseCaseScore_pkey` PRIMARY KEY (`id`)
);

-- CreateTable
CREATE TABLE `ProductEvidenceRelation` (
    `id` VARCHAR(191) NOT NULL,
    `fromId` VARCHAR(191) NOT NULL,
    `toId` VARCHAR(191) NOT NULL,
    `type` VARCHAR(191) NOT NULL,
    `reasons` JSON NOT NULL,
    `evidence` JSON NOT NULL,
    `verifiedAt` DATETIME(3) NOT NULL,

    CONSTRAINT `ProductEvidenceRelation_pkey` PRIMARY KEY (`id`)
);

-- CreateTable
CREATE TABLE `PageManifest` (
    `id` VARCHAR(191) NOT NULL,
    `contentId` VARCHAR(191),
    `pageType` LONGTEXT NOT NULL,
    `slug` VARCHAR(191) NOT NULL,
    `canonicalUrl` VARCHAR(191) NOT NULL,
    `intentKey` VARCHAR(191) NOT NULL,
    `primaryKeyword` LONGTEXT NOT NULL,
    `secondaryKeywords` JSON,
    `entityId` VARCHAR(191),
    `comparisonEntityId` VARCHAR(191),
    `useCaseId` VARCHAR(191),
    `intent` LONGTEXT NOT NULL,
    `status` LONGTEXT NOT NULL DEFAULT 'DRAFT',
    `indexable` TINYINT(1) NOT NULL DEFAULT false,
    `title` LONGTEXT NOT NULL,
    `h1` LONGTEXT NOT NULL,
    `summary` LONGTEXT NOT NULL DEFAULT '',
    `uniqueFacts` JSON NOT NULL DEFAULT '[]',
    `sourceIds` JSON,
    `lastVerified` DATETIME(3),
    `dataCompleteness` DOUBLE,
    `sourceConfidence` DOUBLE,
    `affiliateStatus` LONGTEXT NOT NULL DEFAULT 'AFFILIATE LINK NEEDED',
    `parentCluster` LONGTEXT,
    `parentId` VARCHAR(191),
    `templateVersion` LONGTEXT NOT NULL DEFAULT 'truth-v1',
    `qualityGate` JSON NOT NULL DEFAULT '{}',
    `updatedAt` DATETIME(3) NOT NULL,

    CONSTRAINT `PageManifest_pkey` PRIMARY KEY (`id`)
);

-- CreateTable
CREATE TABLE `ContentAudit` (
    `id` VARCHAR(191) NOT NULL,
    `pageId` VARCHAR(191) NOT NULL,
    `gates` JSON NOT NULL,
    `evidence` JSON NOT NULL,
    `reviewerId` VARCHAR(191) NOT NULL,
    `reviewedAt` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT `ContentAudit_pkey` PRIMARY KEY (`id`)
);

-- CreateTable
CREATE TABLE `PageMetric` (
    `id` VARCHAR(191) NOT NULL,
    `pageId` VARCHAR(191) NOT NULL,
    `impressions` INT,
    `clicks` INT,
    `ctr` DOUBLE,
    `position` DOUBLE,
    `source` LONGTEXT NOT NULL,
    `observedAt` DATETIME(3) NOT NULL,

    CONSTRAINT `PageMetric_pkey` PRIMARY KEY (`id`)
);

-- CreateTable
CREATE TABLE `UseCaseMethod` (
    `id` VARCHAR(191) NOT NULL,
    `key` VARCHAR(191) NOT NULL,
    `useCaseId` VARCHAR(191) NOT NULL,
    `version` VARCHAR(191) NOT NULL,
    `definition` JSON NOT NULL,
    `definitionHash` LONGTEXT NOT NULL,
    `createdAt` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT `UseCaseMethod_pkey` PRIMARY KEY (`id`)
);

-- CreateTable
CREATE TABLE `UseCaseEvaluation` (
    `id` VARCHAR(191) NOT NULL,
    `productId` VARCHAR(191) NOT NULL,
    `useCaseId` VARCHAR(191) NOT NULL,
    `methodId` VARCHAR(191) NOT NULL,
    `methodVersion` VARCHAR(191) NOT NULL,
    `eligibilityStatus` LONGTEXT NOT NULL,
    `score` DOUBLE,
    `scoreMax` DOUBLE,
    `scorePercentage` DOUBLE,
    `scoreStatus` LONGTEXT NOT NULL,
    `reasons` JSON NOT NULL,
    `evidence` JSON NOT NULL,
    `missingFields` JSON NOT NULL,
    `disqualifiers` JSON NOT NULL,
    `fieldProvenance` JSON NOT NULL,
    `qualityGates` JSON NOT NULL,
    `limitations` JSON NOT NULL,
    `inputSnapshot` JSON NOT NULL,
    `inputHash` VARCHAR(191) NOT NULL,
    `resultHash` LONGTEXT NOT NULL,
    `confidence` LONGTEXT NOT NULL,
    `manualReviewRequired` TINYINT(1) NOT NULL,
    `actorId` VARCHAR(191),
    `calculatedAt` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT `UseCaseEvaluation_pkey` PRIMARY KEY (`id`)
);

-- CreateIndex
CREATE UNIQUE INDEX `AdminUser_email_key` ON `AdminUser`(`email`);

-- CreateIndex
CREATE UNIQUE INDEX `Author_slug_key` ON `Author`(`slug`);

-- CreateIndex
CREATE UNIQUE INDEX `Product_slug_key` ON `Product`(`slug`);

-- CreateIndex
CREATE UNIQUE INDEX `Product_sku_key` ON `Product`(`sku`);

-- CreateIndex
CREATE UNIQUE INDEX `Product_amazonAsin_key` ON `Product`(`amazonAsin`);

-- CreateIndex
CREATE INDEX `Product_status_featured_createdAt_idx` ON `Product`(`status`, `featured`, `createdAt`);

-- CreateIndex
CREATE INDEX `Product_brandId_idx` ON `Product`(`brandId`);

-- CreateIndex
CREATE UNIQUE INDEX `Category_slug_key` ON `Category`(`slug`);

-- CreateIndex
CREATE UNIQUE INDEX `Category_path_key` ON `Category`(`path`);

-- CreateIndex
CREATE INDEX `ProductCategory_categoryId_idx` ON `ProductCategory`(`categoryId`);

-- CreateIndex
CREATE UNIQUE INDEX `Brand_slug_key` ON `Brand`(`slug`);

-- CreateIndex
CREATE INDEX `Content_clusterId_idx` ON `Content`(`clusterId`);

-- CreateIndex
CREATE INDEX `Content_type_status_publishedAt_idx` ON `Content`(`type`, `status`, `publishedAt`);

-- CreateIndex
CREATE UNIQUE INDEX `Content_type_slug_key` ON `Content`(`type`, `slug`);

-- CreateIndex
CREATE INDEX `AffiliateClick_createdAt_idx` ON `AffiliateClick`(`createdAt`);

-- CreateIndex
CREATE INDEX `AffiliateClick_productId_createdAt_idx` ON `AffiliateClick`(`productId`, `createdAt`);

-- CreateIndex
CREATE INDEX `AffiliateClick_contentId_createdAt_idx` ON `AffiliateClick`(`contentId`, `createdAt`);

-- CreateIndex
CREATE INDEX `AffiliateClick_ctaPlacement_createdAt_idx` ON `AffiliateClick`(`ctaPlacement`, `createdAt`);

-- CreateIndex
CREATE UNIQUE INDEX `Media_url_key` ON `Media`(`url`);

-- CreateIndex
CREATE UNIQUE INDEX `Media_storageKey_key` ON `Media`(`storageKey`);

-- CreateIndex
CREATE INDEX `AuditLog_createdAt_idx` ON `AuditLog`(`createdAt`);

-- CreateIndex
CREATE INDEX `RateLimit_expiresAt_idx` ON `RateLimit`(`expiresAt`);

-- CreateIndex
CREATE UNIQUE INDEX `AmazonImportRule_categoryId_marketplace_key` ON `AmazonImportRule`(`categoryId`, `marketplace`);

-- CreateIndex
CREATE INDEX `AmazonSearchBatch_expiresAt_idx` ON `AmazonSearchBatch`(`expiresAt`);

-- CreateIndex
CREATE UNIQUE INDEX `AmazonExclusion_categoryId_asin_marketplace_key` ON `AmazonExclusion`(`categoryId`, `asin`, `marketplace`);

-- CreateIndex
CREATE INDEX `AmazonLog_createdAt_idx` ON `AmazonLog`(`createdAt`);

-- CreateIndex
CREATE UNIQUE INDEX `ContentCluster_slug_key` ON `ContentCluster`(`slug`);

-- CreateIndex
CREATE INDEX `EditorialRecord_kind_updatedAt_idx` ON `EditorialRecord`(`kind`, `updatedAt`);

-- CreateIndex
CREATE INDEX `EvidenceSource_sourceType_idx` ON `EvidenceSource`(`sourceType`);

-- CreateIndex
CREATE INDEX `ProductSpec_productId_specKey_idx` ON `ProductSpec`(`productId`, `specKey`);

-- CreateIndex
CREATE UNIQUE INDEX `UseCase_slug_key` ON `UseCase`(`slug`);

-- CreateIndex
CREATE UNIQUE INDEX `ProductUseCaseScore_productId_useCaseId_key` ON `ProductUseCaseScore`(`productId`, `useCaseId`);

-- CreateIndex
CREATE UNIQUE INDEX `ProductEvidenceRelation_fromId_toId_type_key` ON `ProductEvidenceRelation`(`fromId`, `toId`, `type`);

-- CreateIndex
CREATE UNIQUE INDEX `PageManifest_contentId_key` ON `PageManifest`(`contentId`);

-- CreateIndex
CREATE UNIQUE INDEX `PageManifest_slug_key` ON `PageManifest`(`slug`);

-- CreateIndex
CREATE UNIQUE INDEX `PageManifest_canonicalUrl_key` ON `PageManifest`(`canonicalUrl`);

-- CreateIndex
CREATE UNIQUE INDEX `PageManifest_intentKey_key` ON `PageManifest`(`intentKey`);

-- CreateIndex
CREATE INDEX `UseCaseMethod_useCaseId_idx` ON `UseCaseMethod`(`useCaseId`);

-- CreateIndex
CREATE UNIQUE INDEX `UseCaseMethod_key_version_key` ON `UseCaseMethod`(`key`, `version`);

-- CreateIndex
CREATE INDEX `UseCaseEvaluation_productId_useCaseId_methodVersion_idx` ON `UseCaseEvaluation`(`productId`, `useCaseId`, `methodVersion`);

-- CreateIndex
CREATE INDEX `UseCaseEvaluation_inputHash_idx` ON `UseCaseEvaluation`(`inputHash`);

-- AddForeignKey
ALTER TABLE `Product` ADD CONSTRAINT `Product_brandId_fkey` FOREIGN KEY (`brandId`) REFERENCES `Brand`(`id`) ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE `ProductImage` ADD CONSTRAINT `ProductImage_productId_fkey` FOREIGN KEY (`productId`) REFERENCES `Product`(`id`) ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE `ProductRelation` ADD CONSTRAINT `ProductRelation_fromId_fkey` FOREIGN KEY (`fromId`) REFERENCES `Product`(`id`) ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE `ProductRelation` ADD CONSTRAINT `ProductRelation_toId_fkey` FOREIGN KEY (`toId`) REFERENCES `Product`(`id`) ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE `Category` ADD CONSTRAINT `Category_parentId_fkey` FOREIGN KEY (`parentId`) REFERENCES `Category`(`id`) ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE `ProductCategory` ADD CONSTRAINT `ProductCategory_productId_fkey` FOREIGN KEY (`productId`) REFERENCES `Product`(`id`) ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE `ProductCategory` ADD CONSTRAINT `ProductCategory_categoryId_fkey` FOREIGN KEY (`categoryId`) REFERENCES `Category`(`id`) ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE `Content` ADD CONSTRAINT `Content_clusterId_fkey` FOREIGN KEY (`clusterId`) REFERENCES `ContentCluster`(`id`) ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE `Content` ADD CONSTRAINT `Content_authorId_fkey` FOREIGN KEY (`authorId`) REFERENCES `Author`(`id`) ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE `Content` ADD CONSTRAINT `Content_reviewerId_fkey` FOREIGN KEY (`reviewerId`) REFERENCES `Author`(`id`) ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE `ContentProduct` ADD CONSTRAINT `ContentProduct_contentId_fkey` FOREIGN KEY (`contentId`) REFERENCES `Content`(`id`) ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE `ContentProduct` ADD CONSTRAINT `ContentProduct_productId_fkey` FOREIGN KEY (`productId`) REFERENCES `Product`(`id`) ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE `ContentCategory` ADD CONSTRAINT `ContentCategory_contentId_fkey` FOREIGN KEY (`contentId`) REFERENCES `Content`(`id`) ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE `ContentCategory` ADD CONSTRAINT `ContentCategory_categoryId_fkey` FOREIGN KEY (`categoryId`) REFERENCES `Category`(`id`) ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE `RelatedContent` ADD CONSTRAINT `RelatedContent_fromId_fkey` FOREIGN KEY (`fromId`) REFERENCES `Content`(`id`) ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE `RelatedContent` ADD CONSTRAINT `RelatedContent_toId_fkey` FOREIGN KEY (`toId`) REFERENCES `Content`(`id`) ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE `FAQItem` ADD CONSTRAINT `FAQItem_contentId_fkey` FOREIGN KEY (`contentId`) REFERENCES `Content`(`id`) ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE `SourceReference` ADD CONSTRAINT `SourceReference_contentId_fkey` FOREIGN KEY (`contentId`) REFERENCES `Content`(`id`) ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE `AffiliateClick` ADD CONSTRAINT `AffiliateClick_productId_fkey` FOREIGN KEY (`productId`) REFERENCES `Product`(`id`) ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE `AffiliateClick` ADD CONSTRAINT `AffiliateClick_contentId_fkey` FOREIGN KEY (`contentId`) REFERENCES `Content`(`id`) ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE `NavigationItem` ADD CONSTRAINT `NavigationItem_parentId_fkey` FOREIGN KEY (`parentId`) REFERENCES `NavigationItem`(`id`) ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE `AuditLog` ADD CONSTRAINT `AuditLog_adminId_fkey` FOREIGN KEY (`adminId`) REFERENCES `AdminUser`(`id`) ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE `ContentCluster` ADD CONSTRAINT `ContentCluster_pillarId_fkey` FOREIGN KEY (`pillarId`) REFERENCES `Content`(`id`) ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE `ClusterProduct` ADD CONSTRAINT `ClusterProduct_clusterId_fkey` FOREIGN KEY (`clusterId`) REFERENCES `ContentCluster`(`id`) ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE `ClusterProduct` ADD CONSTRAINT `ClusterProduct_productId_fkey` FOREIGN KEY (`productId`) REFERENCES `Product`(`id`) ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE `ClusterCategory` ADD CONSTRAINT `ClusterCategory_clusterId_fkey` FOREIGN KEY (`clusterId`) REFERENCES `ContentCluster`(`id`) ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE `ClusterCategory` ADD CONSTRAINT `ClusterCategory_categoryId_fkey` FOREIGN KEY (`categoryId`) REFERENCES `Category`(`id`) ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE `ProductSpec` ADD CONSTRAINT `ProductSpec_productId_fkey` FOREIGN KEY (`productId`) REFERENCES `Product`(`id`) ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE `ProductSpec` ADD CONSTRAINT `ProductSpec_sourceId_fkey` FOREIGN KEY (`sourceId`) REFERENCES `EvidenceSource`(`id`) ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE `ProductUseCaseScore` ADD CONSTRAINT `ProductUseCaseScore_productId_fkey` FOREIGN KEY (`productId`) REFERENCES `Product`(`id`) ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE `ProductUseCaseScore` ADD CONSTRAINT `ProductUseCaseScore_useCaseId_fkey` FOREIGN KEY (`useCaseId`) REFERENCES `UseCase`(`id`) ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE `ProductEvidenceRelation` ADD CONSTRAINT `ProductEvidenceRelation_fromId_fkey` FOREIGN KEY (`fromId`) REFERENCES `Product`(`id`) ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE `ProductEvidenceRelation` ADD CONSTRAINT `ProductEvidenceRelation_toId_fkey` FOREIGN KEY (`toId`) REFERENCES `Product`(`id`) ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE `PageManifest` ADD CONSTRAINT `PageManifest_contentId_fkey` FOREIGN KEY (`contentId`) REFERENCES `Content`(`id`) ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE `PageManifest` ADD CONSTRAINT `PageManifest_parentId_fkey` FOREIGN KEY (`parentId`) REFERENCES `PageManifest`(`id`) ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE `ContentAudit` ADD CONSTRAINT `ContentAudit_pageId_fkey` FOREIGN KEY (`pageId`) REFERENCES `PageManifest`(`id`) ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE `PageMetric` ADD CONSTRAINT `PageMetric_pageId_fkey` FOREIGN KEY (`pageId`) REFERENCES `PageManifest`(`id`) ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE `UseCaseMethod` ADD CONSTRAINT `UseCaseMethod_useCaseId_fkey` FOREIGN KEY (`useCaseId`) REFERENCES `UseCase`(`id`) ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE `UseCaseEvaluation` ADD CONSTRAINT `UseCaseEvaluation_productId_fkey` FOREIGN KEY (`productId`) REFERENCES `Product`(`id`) ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE `UseCaseEvaluation` ADD CONSTRAINT `UseCaseEvaluation_useCaseId_fkey` FOREIGN KEY (`useCaseId`) REFERENCES `UseCase`(`id`) ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE `UseCaseEvaluation` ADD CONSTRAINT `UseCaseEvaluation_methodId_fkey` FOREIGN KEY (`methodId`) REFERENCES `UseCaseMethod`(`id`) ON DELETE RESTRICT ON UPDATE CASCADE;
SET FOREIGN_KEY_CHECKS=1;
