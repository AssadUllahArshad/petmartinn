-- CreateSchema
CREATE SCHEMA IF NOT EXISTS "public";

-- CreateEnum
CREATE TYPE "Status" AS ENUM ('DRAFT', 'NEEDS_REVIEW', 'REVIEWED', 'PUBLISHED');

-- CreateEnum
CREATE TYPE "ContentType" AS ENUM ('BUYING_GUIDE', 'BEST_GUIDE', 'REVIEW', 'COMPARISON', 'ALTERNATIVES', 'HOW_TO', 'ADVICE', 'DOG_BREED', 'CAT_BREED', 'HEALTH', 'BLOG', 'PAGE');

-- CreateEnum
CREATE TYPE "Role" AS ENUM ('OWNER', 'EDITOR');

-- CreateTable
CREATE TABLE "AdminUser" (
    "id" TEXT NOT NULL,
    "email" TEXT NOT NULL,
    "name" TEXT NOT NULL,
    "passwordHash" TEXT NOT NULL,
    "role" "Role" NOT NULL DEFAULT 'EDITOR',
    "active" BOOLEAN NOT NULL DEFAULT true,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "AdminUser_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "Author" (
    "id" TEXT NOT NULL,
    "name" TEXT NOT NULL,
    "slug" TEXT NOT NULL,
    "bio" TEXT NOT NULL DEFAULT '',
    "image" TEXT,
    "jobTitle" TEXT,
    "credentials" TEXT,
    "expertise" TEXT[] DEFAULT ARRAY[]::TEXT[],
    "socialLinks" JSONB NOT NULL DEFAULT '{}',
    "type" TEXT NOT NULL DEFAULT 'Editorial',

    CONSTRAINT "Author_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "Product" (
    "research" JSONB NOT NULL DEFAULT '{}',
    "id" TEXT NOT NULL,
    "title" TEXT NOT NULL,
    "slug" TEXT NOT NULL,
    "sku" TEXT,
    "brandId" TEXT,
    "valueNotes" TEXT NOT NULL DEFAULT '',
    "specifications" TEXT NOT NULL DEFAULT '',
    "priceTier" TEXT NOT NULL DEFAULT '',
    "popularitySignal" TEXT NOT NULL DEFAULT '',
    "commercialIntent" TEXT NOT NULL DEFAULT '',
    "keywordDemand" TEXT NOT NULL DEFAULT '',
    "productPriority" TEXT NOT NULL DEFAULT '',
    "editorialSummary" TEXT NOT NULL DEFAULT '',
    "ourTake" TEXT NOT NULL DEFAULT '',
    "keywords" TEXT[] DEFAULT ARRAY[]::TEXT[],
    "ratingVerified" BOOLEAN NOT NULL DEFAULT false,
    "shortDescription" TEXT NOT NULL DEFAULT '',
    "description" TEXT NOT NULL DEFAULT '',
    "features" TEXT[] DEFAULT ARRAY[]::TEXT[],
    "pros" TEXT[] DEFAULT ARRAY[]::TEXT[],
    "cons" TEXT[] DEFAULT ARRAY[]::TEXT[],
    "bestFor" TEXT NOT NULL DEFAULT '',
    "notIdealFor" TEXT NOT NULL DEFAULT '',
    "mainImage" TEXT NOT NULL DEFAULT '/images/product-harness.svg',
    "imageAlt" TEXT NOT NULL DEFAULT '',
    "price" DECIMAL(10,2),
    "oldPrice" DECIMAL(10,2),
    "currency" TEXT NOT NULL DEFAULT 'USD',
    "rating" DOUBLE PRECISION,
    "reviewCount" INTEGER,
    "badge" TEXT,
    "featured" BOOLEAN NOT NULL DEFAULT false,
    "status" "Status" NOT NULL DEFAULT 'DRAFT',
    "source" TEXT NOT NULL DEFAULT 'MANUAL',
    "amazonTitleManaged" BOOLEAN NOT NULL DEFAULT false,
    "amazonAsin" TEXT,
    "amazonMarketplace" TEXT,
    "amazonProductUrl" TEXT,
    "amazonAffiliateUrl" TEXT,
    "amazonCategory" TEXT,
    "amazonCommissionRate" DOUBLE PRECISION,
    "estimatedCommissionPerSale" DECIMAL(12,4),
    "amazonCommissionSource" TEXT,
    "amazonLastSyncAt" TIMESTAMP(3),
    "amazonExpiresAt" TIMESTAMP(3),
    "amazonSyncStatus" TEXT,
    "amazonAvailability" TEXT,
    "amazonBrandName" TEXT,
    "amazonOpportunityScore" DOUBLE PRECISION,
    "amazonManagedFields" JSONB NOT NULL DEFAULT '["price","availability","images","brand"]',
    "affiliateClicks" INTEGER,
    "outboundCtr" DOUBLE PRECISION,
    "observedConversionRate" DOUBLE PRECISION,
    "observedEarnings" DECIMAL(14,4),
    "earningsPerClick" DECIMAL(14,6),
    "performanceSource" TEXT,
    "performanceMeasuredAt" TIMESTAMP(3),
    "performanceWindowStart" TIMESTAMP(3),
    "performanceWindowEnd" TIMESTAMP(3),
    "merchant" TEXT NOT NULL DEFAULT 'Amazon',
    "affiliateUrl" TEXT NOT NULL,
    "buttonText" TEXT NOT NULL DEFAULT 'Shop Now',
    "openNewTab" BOOLEAN NOT NULL DEFAULT true,
    "trackClicks" BOOLEAN NOT NULL DEFAULT true,
    "affiliateDisclosure" TEXT NOT NULL DEFAULT '',
    "isDemo" BOOLEAN NOT NULL DEFAULT false,
    "publishedAt" TIMESTAMP(3),
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,
    "seo" JSONB NOT NULL DEFAULT '{}',
    "aeo" JSONB NOT NULL DEFAULT '{}',

    CONSTRAINT "Product_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "ProductImage" (
    "id" TEXT NOT NULL,
    "productId" TEXT NOT NULL,
    "url" TEXT NOT NULL,
    "alt" TEXT NOT NULL,
    "order" INTEGER NOT NULL DEFAULT 0,

    CONSTRAINT "ProductImage_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "ProductRelation" (
    "fromId" TEXT NOT NULL,
    "toId" TEXT NOT NULL,

    CONSTRAINT "ProductRelation_pkey" PRIMARY KEY ("fromId","toId")
);

-- CreateTable
CREATE TABLE "Category" (
    "id" TEXT NOT NULL,
    "name" TEXT NOT NULL,
    "slug" TEXT NOT NULL,
    "path" TEXT NOT NULL,
    "parentId" TEXT,
    "image" TEXT NOT NULL DEFAULT '/images/product-harness.svg',
    "icon" TEXT NOT NULL DEFAULT 'paw',
    "intro" TEXT NOT NULL DEFAULT '',
    "body" TEXT NOT NULL DEFAULT '',
    "featured" BOOLEAN NOT NULL DEFAULT false,
    "status" "Status" NOT NULL DEFAULT 'DRAFT',
    "order" INTEGER NOT NULL DEFAULT 0,
    "seo" JSONB NOT NULL DEFAULT '{}',
    "aeo" JSONB NOT NULL DEFAULT '{}',
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "Category_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "ProductCategory" (
    "productId" TEXT NOT NULL,
    "categoryId" TEXT NOT NULL,
    "primary" BOOLEAN NOT NULL DEFAULT false,

    CONSTRAINT "ProductCategory_pkey" PRIMARY KEY ("productId","categoryId")
);

-- CreateTable
CREATE TABLE "Brand" (
    "id" TEXT NOT NULL,
    "name" TEXT NOT NULL,
    "slug" TEXT NOT NULL,
    "logo" TEXT,
    "description" TEXT NOT NULL DEFAULT '',
    "body" TEXT NOT NULL DEFAULT '',
    "featured" BOOLEAN NOT NULL DEFAULT false,
    "status" "Status" NOT NULL DEFAULT 'DRAFT',
    "seo" JSONB NOT NULL DEFAULT '{}',
    "aeo" JSONB NOT NULL DEFAULT '{}',
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "Brand_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "Content" (
    "production" JSONB NOT NULL DEFAULT '{}',
    "id" TEXT NOT NULL,
    "clusterId" TEXT,
    "reviewMethod" TEXT NOT NULL DEFAULT 'Editorial Research',
    "type" "ContentType" NOT NULL,
    "title" TEXT NOT NULL,
    "slug" TEXT NOT NULL,
    "species" TEXT NOT NULL DEFAULT 'dogs',
    "excerpt" TEXT NOT NULL DEFAULT '',
    "image" TEXT,
    "imageAlt" TEXT NOT NULL DEFAULT '',
    "blocks" JSONB NOT NULL DEFAULT '[]',
    "specialized" JSONB NOT NULL DEFAULT '{}',
    "seo" JSONB NOT NULL DEFAULT '{}',
    "aeo" JSONB NOT NULL DEFAULT '{}',
    "tags" TEXT[] DEFAULT ARRAY[]::TEXT[],
    "authorId" TEXT,
    "reviewerId" TEXT,
    "reviewedAt" TIMESTAMP(3),
    "emergencyWarning" TEXT NOT NULL DEFAULT '',
    "disclaimer" TEXT NOT NULL DEFAULT '',
    "status" "Status" NOT NULL DEFAULT 'DRAFT',
    "publishedAt" TIMESTAMP(3),
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "Content_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "ContentProduct" (
    "contentId" TEXT NOT NULL,
    "productId" TEXT NOT NULL,
    "label" TEXT NOT NULL DEFAULT '',
    "reason" TEXT NOT NULL DEFAULT '',
    "order" INTEGER NOT NULL DEFAULT 0,

    CONSTRAINT "ContentProduct_pkey" PRIMARY KEY ("contentId","productId")
);

-- CreateTable
CREATE TABLE "ContentCategory" (
    "contentId" TEXT NOT NULL,
    "categoryId" TEXT NOT NULL,

    CONSTRAINT "ContentCategory_pkey" PRIMARY KEY ("contentId","categoryId")
);

-- CreateTable
CREATE TABLE "RelatedContent" (
    "fromId" TEXT NOT NULL,
    "toId" TEXT NOT NULL,

    CONSTRAINT "RelatedContent_pkey" PRIMARY KEY ("fromId","toId")
);

-- CreateTable
CREATE TABLE "FAQItem" (
    "id" TEXT NOT NULL,
    "contentId" TEXT NOT NULL,
    "question" TEXT NOT NULL,
    "answer" TEXT NOT NULL,
    "order" INTEGER NOT NULL DEFAULT 0,

    CONSTRAINT "FAQItem_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "SourceReference" (
    "id" TEXT NOT NULL,
    "contentId" TEXT NOT NULL,
    "title" TEXT NOT NULL,
    "url" TEXT NOT NULL,
    "accessedAt" TIMESTAMP(3),

    CONSTRAINT "SourceReference_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "AffiliateClick" (
    "id" TEXT NOT NULL,
    "productId" TEXT,
    "productTitle" TEXT NOT NULL,
    "categoryNames" TEXT[] DEFAULT ARRAY[]::TEXT[],
    "brandName" TEXT,
    "merchant" TEXT NOT NULL,
    "contentId" TEXT,
    "contentTitle" TEXT,
    "ctaText" TEXT,
    "trackingLabel" TEXT,
    "ctaPlacement" TEXT,
    "sourcePage" TEXT,
    "referrer" TEXT,
    "campaign" TEXT,
    "utmSource" TEXT,
    "utmMedium" TEXT,
    "utmCampaign" TEXT,
    "device" TEXT,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT "AffiliateClick_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "Media" (
    "id" TEXT NOT NULL,
    "filename" TEXT NOT NULL,
    "url" TEXT NOT NULL,
    "storageKey" TEXT NOT NULL,
    "mimeType" TEXT NOT NULL,
    "alt" TEXT NOT NULL DEFAULT '',
    "caption" TEXT NOT NULL DEFAULT '',
    "title" TEXT NOT NULL DEFAULT '',
    "width" INTEGER NOT NULL,
    "height" INTEGER NOT NULL,
    "bytes" INTEGER NOT NULL,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT "Media_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "NavigationItem" (
    "id" TEXT NOT NULL,
    "label" TEXT NOT NULL,
    "href" TEXT NOT NULL,
    "location" TEXT NOT NULL DEFAULT 'header',
    "parentId" TEXT,
    "order" INTEGER NOT NULL DEFAULT 0,
    "visible" BOOLEAN NOT NULL DEFAULT true,
    "featured" BOOLEAN NOT NULL DEFAULT false,

    CONSTRAINT "NavigationItem_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "SiteSetting" (
    "key" TEXT NOT NULL,
    "value" JSONB NOT NULL,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "SiteSetting_pkey" PRIMARY KEY ("key")
);

-- CreateTable
CREATE TABLE "AuditLog" (
    "id" TEXT NOT NULL,
    "adminId" TEXT,
    "action" TEXT NOT NULL,
    "entity" TEXT NOT NULL,
    "entityId" TEXT,
    "detail" TEXT,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT "AuditLog_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "RateLimit" (
    "key" TEXT NOT NULL,
    "count" INTEGER NOT NULL DEFAULT 1,
    "expiresAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "RateLimit_pkey" PRIMARY KEY ("key")
);

-- CreateTable
CREATE TABLE "AmazonImportRule" (
    "id" TEXT NOT NULL,
    "categoryId" TEXT NOT NULL,
    "marketplace" TEXT NOT NULL,
    "searchIndex" TEXT NOT NULL DEFAULT 'PetSupplies',
    "browseNodeId" TEXT,
    "exactTerms" TEXT[],
    "excludedTerms" TEXT[] DEFAULT ARRAY[]::TEXT[],
    "fallbacks" JSONB NOT NULL DEFAULT '[]',
    "commissionRate" DOUBLE PRECISION,
    "commissionSource" TEXT,
    "commissionVerifiedAt" TIMESTAMP(3),
    "commissionValidUntil" TIMESTAMP(3),
    "syncFields" TEXT[] DEFAULT ARRAY['price', 'availability', 'images', 'brand']::TEXT[],
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "AmazonImportRule_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "AmazonSearchBatch" (
    "id" TEXT NOT NULL,
    "adminId" TEXT NOT NULL,
    "categoryId" TEXT NOT NULL,
    "marketplace" TEXT NOT NULL,
    "mock" BOOLEAN NOT NULL,
    "query" JSONB NOT NULL,
    "results" JSONB NOT NULL,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "expiresAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "AmazonSearchBatch_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "AmazonExclusion" (
    "id" TEXT NOT NULL,
    "categoryId" TEXT NOT NULL,
    "asin" TEXT NOT NULL,
    "marketplace" TEXT NOT NULL,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT "AmazonExclusion_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "AmazonLog" (
    "id" TEXT NOT NULL,
    "adminId" TEXT,
    "kind" TEXT NOT NULL,
    "status" TEXT NOT NULL,
    "message" TEXT NOT NULL,
    "asin" TEXT,
    "categoryId" TEXT,
    "marketplace" TEXT,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT "AmazonLog_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "ContentCluster" (
    "planning" JSONB NOT NULL DEFAULT '{}',
    "id" TEXT NOT NULL,
    "name" TEXT NOT NULL,
    "slug" TEXT NOT NULL,
    "primaryTopic" TEXT NOT NULL,
    "primaryKeyword" TEXT NOT NULL DEFAULT '',
    "kind" TEXT NOT NULL DEFAULT 'TOPIC',
    "demandEvidence" TEXT NOT NULL DEFAULT '',
    "qualification" JSONB NOT NULL DEFAULT '{}',
    "targets" JSONB NOT NULL DEFAULT '{}',
    "status" "Status" NOT NULL DEFAULT 'DRAFT',
    "pillarId" TEXT,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "ContentCluster_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "ClusterProduct" (
    "clusterId" TEXT NOT NULL,
    "productId" TEXT NOT NULL,

    CONSTRAINT "ClusterProduct_pkey" PRIMARY KEY ("clusterId","productId")
);

-- CreateTable
CREATE TABLE "ClusterCategory" (
    "clusterId" TEXT NOT NULL,
    "categoryId" TEXT NOT NULL,

    CONSTRAINT "ClusterCategory_pkey" PRIMARY KEY ("clusterId","categoryId")
);

-- CreateTable
CREATE TABLE "EditorialRecord" (
    "id" TEXT NOT NULL,
    "kind" TEXT NOT NULL,
    "title" TEXT NOT NULL,
    "data" JSONB NOT NULL DEFAULT '{}',
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "EditorialRecord_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "EvidenceSource" (
    "publisher" TEXT,
    "retrievedAt" TIMESTAMP(3),
    "status" TEXT,
    "id" TEXT NOT NULL,
    "title" TEXT NOT NULL,
    "url" TEXT NOT NULL,
    "sourceType" TEXT NOT NULL,
    "verifiedAt" TIMESTAMP(3),
    "notes" TEXT NOT NULL DEFAULT '',
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT "EvidenceSource_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "ProductSpec" (
    "valueState" TEXT,
    "stateReason" TEXT,
    "resolvedBy" TEXT,
    "resolvedAt" TIMESTAMP(3),
    "id" TEXT NOT NULL,
    "productId" TEXT NOT NULL,
    "specKey" TEXT NOT NULL,
    "specValue" JSONB NOT NULL,
    "valueType" TEXT NOT NULL,
    "unit" TEXT,
    "sourceId" TEXT NOT NULL,
    "verifiedAt" TIMESTAMP(3) NOT NULL,
    "confidence" DOUBLE PRECISION NOT NULL,
    "isVolatile" BOOLEAN NOT NULL DEFAULT false,
    "validUntil" TIMESTAMP(3),
    "decisionCritical" BOOLEAN NOT NULL DEFAULT false,
    "conflictStatus" TEXT NOT NULL DEFAULT 'NONE',
    "conflictNotes" TEXT NOT NULL DEFAULT '',
    "resolution" TEXT NOT NULL DEFAULT 'UNRESOLVED',
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT "ProductSpec_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "UseCase" (
    "decisionModel" JSONB,
    "id" TEXT NOT NULL,
    "name" TEXT NOT NULL,
    "slug" TEXT NOT NULL,
    "requirements" JSONB NOT NULL DEFAULT '[]',
    "exclusions" JSONB NOT NULL DEFAULT '[]',
    "methodVersion" TEXT NOT NULL,

    CONSTRAINT "UseCase_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "ProductUseCaseScore" (
    "id" TEXT NOT NULL,
    "productId" TEXT NOT NULL,
    "useCaseId" TEXT NOT NULL,
    "score" DOUBLE PRECISION,
    "eligibilityStatus" TEXT NOT NULL,
    "reasons" JSONB NOT NULL,
    "evidence" JSONB NOT NULL,
    "methodVersion" TEXT NOT NULL,
    "calculatedAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT "ProductUseCaseScore_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "ProductEvidenceRelation" (
    "id" TEXT NOT NULL,
    "fromId" TEXT NOT NULL,
    "toId" TEXT NOT NULL,
    "type" TEXT NOT NULL,
    "reasons" JSONB NOT NULL,
    "evidence" JSONB NOT NULL,
    "verifiedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "ProductEvidenceRelation_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "PageManifest" (
    "id" TEXT NOT NULL,
    "contentId" TEXT,
    "pageType" TEXT NOT NULL,
    "slug" TEXT NOT NULL,
    "canonicalUrl" TEXT NOT NULL,
    "intentKey" TEXT NOT NULL,
    "primaryKeyword" TEXT NOT NULL,
    "secondaryKeywords" TEXT[] DEFAULT ARRAY[]::TEXT[],
    "entityId" TEXT,
    "comparisonEntityId" TEXT,
    "useCaseId" TEXT,
    "intent" TEXT NOT NULL,
    "status" TEXT NOT NULL DEFAULT 'DRAFT',
    "indexable" BOOLEAN NOT NULL DEFAULT false,
    "title" TEXT NOT NULL,
    "h1" TEXT NOT NULL,
    "summary" TEXT NOT NULL DEFAULT '',
    "uniqueFacts" JSONB NOT NULL DEFAULT '[]',
    "sourceIds" TEXT[] DEFAULT ARRAY[]::TEXT[],
    "lastVerified" TIMESTAMP(3),
    "dataCompleteness" DOUBLE PRECISION,
    "sourceConfidence" DOUBLE PRECISION,
    "affiliateStatus" TEXT NOT NULL DEFAULT 'AFFILIATE LINK NEEDED',
    "parentCluster" TEXT,
    "parentId" TEXT,
    "templateVersion" TEXT NOT NULL DEFAULT 'truth-v1',
    "qualityGate" JSONB NOT NULL DEFAULT '{}',
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "PageManifest_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "ContentAudit" (
    "id" TEXT NOT NULL,
    "pageId" TEXT NOT NULL,
    "gates" JSONB NOT NULL,
    "evidence" JSONB NOT NULL,
    "reviewerId" TEXT NOT NULL,
    "reviewedAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT "ContentAudit_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "PageMetric" (
    "id" TEXT NOT NULL,
    "pageId" TEXT NOT NULL,
    "impressions" INTEGER,
    "clicks" INTEGER,
    "ctr" DOUBLE PRECISION,
    "position" DOUBLE PRECISION,
    "source" TEXT NOT NULL,
    "observedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "PageMetric_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "UseCaseMethod" (
    "id" TEXT NOT NULL,
    "key" TEXT NOT NULL,
    "useCaseId" TEXT NOT NULL,
    "version" TEXT NOT NULL,
    "definition" JSONB NOT NULL,
    "definitionHash" TEXT NOT NULL,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT "UseCaseMethod_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "UseCaseEvaluation" (
    "id" TEXT NOT NULL,
    "productId" TEXT NOT NULL,
    "useCaseId" TEXT NOT NULL,
    "methodId" TEXT NOT NULL,
    "methodVersion" TEXT NOT NULL,
    "eligibilityStatus" TEXT NOT NULL,
    "score" DOUBLE PRECISION,
    "scoreMax" DOUBLE PRECISION,
    "scorePercentage" DOUBLE PRECISION,
    "scoreStatus" TEXT NOT NULL,
    "reasons" JSONB NOT NULL,
    "evidence" JSONB NOT NULL,
    "missingFields" JSONB NOT NULL,
    "disqualifiers" JSONB NOT NULL,
    "fieldProvenance" JSONB NOT NULL,
    "qualityGates" JSONB NOT NULL,
    "limitations" JSONB NOT NULL,
    "inputSnapshot" JSONB NOT NULL,
    "inputHash" TEXT NOT NULL,
    "resultHash" TEXT NOT NULL,
    "confidence" TEXT NOT NULL,
    "manualReviewRequired" BOOLEAN NOT NULL,
    "actorId" TEXT,
    "calculatedAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT "UseCaseEvaluation_pkey" PRIMARY KEY ("id")
);

-- CreateIndex
CREATE UNIQUE INDEX "AdminUser_email_key" ON "AdminUser"("email");

-- CreateIndex
CREATE UNIQUE INDEX "Author_slug_key" ON "Author"("slug");

-- CreateIndex
CREATE UNIQUE INDEX "Product_slug_key" ON "Product"("slug");

-- CreateIndex
CREATE UNIQUE INDEX "Product_sku_key" ON "Product"("sku");

-- CreateIndex
CREATE UNIQUE INDEX "Product_amazonAsin_key" ON "Product"("amazonAsin");

-- CreateIndex
CREATE INDEX "Product_status_featured_createdAt_idx" ON "Product"("status", "featured", "createdAt");

-- CreateIndex
CREATE INDEX "Product_brandId_idx" ON "Product"("brandId");

-- CreateIndex
CREATE UNIQUE INDEX "Category_slug_key" ON "Category"("slug");

-- CreateIndex
CREATE UNIQUE INDEX "Category_path_key" ON "Category"("path");

-- CreateIndex
CREATE INDEX "ProductCategory_categoryId_idx" ON "ProductCategory"("categoryId");

-- CreateIndex
CREATE UNIQUE INDEX "Brand_slug_key" ON "Brand"("slug");

-- CreateIndex
CREATE INDEX "Content_clusterId_idx" ON "Content"("clusterId");

-- CreateIndex
CREATE INDEX "Content_type_status_publishedAt_idx" ON "Content"("type", "status", "publishedAt");

-- CreateIndex
CREATE UNIQUE INDEX "Content_type_slug_key" ON "Content"("type", "slug");

-- CreateIndex
CREATE INDEX "AffiliateClick_createdAt_idx" ON "AffiliateClick"("createdAt");

-- CreateIndex
CREATE INDEX "AffiliateClick_productId_createdAt_idx" ON "AffiliateClick"("productId", "createdAt");

-- CreateIndex
CREATE INDEX "AffiliateClick_contentId_createdAt_idx" ON "AffiliateClick"("contentId", "createdAt");

-- CreateIndex
CREATE INDEX "AffiliateClick_ctaPlacement_createdAt_idx" ON "AffiliateClick"("ctaPlacement", "createdAt");

-- CreateIndex
CREATE UNIQUE INDEX "Media_url_key" ON "Media"("url");

-- CreateIndex
CREATE UNIQUE INDEX "Media_storageKey_key" ON "Media"("storageKey");

-- CreateIndex
CREATE INDEX "AuditLog_createdAt_idx" ON "AuditLog"("createdAt");

-- CreateIndex
CREATE INDEX "RateLimit_expiresAt_idx" ON "RateLimit"("expiresAt");

-- CreateIndex
CREATE UNIQUE INDEX "AmazonImportRule_categoryId_marketplace_key" ON "AmazonImportRule"("categoryId", "marketplace");

-- CreateIndex
CREATE INDEX "AmazonSearchBatch_expiresAt_idx" ON "AmazonSearchBatch"("expiresAt");

-- CreateIndex
CREATE UNIQUE INDEX "AmazonExclusion_categoryId_asin_marketplace_key" ON "AmazonExclusion"("categoryId", "asin", "marketplace");

-- CreateIndex
CREATE INDEX "AmazonLog_createdAt_idx" ON "AmazonLog"("createdAt");

-- CreateIndex
CREATE UNIQUE INDEX "ContentCluster_slug_key" ON "ContentCluster"("slug");

-- CreateIndex
CREATE INDEX "EditorialRecord_kind_updatedAt_idx" ON "EditorialRecord"("kind", "updatedAt");

-- CreateIndex
CREATE INDEX "EvidenceSource_sourceType_idx" ON "EvidenceSource"("sourceType");

-- CreateIndex
CREATE INDEX "ProductSpec_productId_specKey_idx" ON "ProductSpec"("productId", "specKey");

-- CreateIndex
CREATE UNIQUE INDEX "UseCase_slug_key" ON "UseCase"("slug");

-- CreateIndex
CREATE UNIQUE INDEX "ProductUseCaseScore_productId_useCaseId_key" ON "ProductUseCaseScore"("productId", "useCaseId");

-- CreateIndex
CREATE UNIQUE INDEX "ProductEvidenceRelation_fromId_toId_type_key" ON "ProductEvidenceRelation"("fromId", "toId", "type");

-- CreateIndex
CREATE UNIQUE INDEX "PageManifest_contentId_key" ON "PageManifest"("contentId");

-- CreateIndex
CREATE UNIQUE INDEX "PageManifest_slug_key" ON "PageManifest"("slug");

-- CreateIndex
CREATE UNIQUE INDEX "PageManifest_canonicalUrl_key" ON "PageManifest"("canonicalUrl");

-- CreateIndex
CREATE UNIQUE INDEX "PageManifest_intentKey_key" ON "PageManifest"("intentKey");

-- CreateIndex
CREATE INDEX "UseCaseMethod_useCaseId_idx" ON "UseCaseMethod"("useCaseId");

-- CreateIndex
CREATE UNIQUE INDEX "UseCaseMethod_key_version_key" ON "UseCaseMethod"("key", "version");

-- CreateIndex
CREATE INDEX "UseCaseEvaluation_productId_useCaseId_methodVersion_idx" ON "UseCaseEvaluation"("productId", "useCaseId", "methodVersion");

-- CreateIndex
CREATE INDEX "UseCaseEvaluation_inputHash_idx" ON "UseCaseEvaluation"("inputHash");

-- AddForeignKey
ALTER TABLE "Product" ADD CONSTRAINT "Product_brandId_fkey" FOREIGN KEY ("brandId") REFERENCES "Brand"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "ProductImage" ADD CONSTRAINT "ProductImage_productId_fkey" FOREIGN KEY ("productId") REFERENCES "Product"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "ProductRelation" ADD CONSTRAINT "ProductRelation_fromId_fkey" FOREIGN KEY ("fromId") REFERENCES "Product"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "ProductRelation" ADD CONSTRAINT "ProductRelation_toId_fkey" FOREIGN KEY ("toId") REFERENCES "Product"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "Category" ADD CONSTRAINT "Category_parentId_fkey" FOREIGN KEY ("parentId") REFERENCES "Category"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "ProductCategory" ADD CONSTRAINT "ProductCategory_productId_fkey" FOREIGN KEY ("productId") REFERENCES "Product"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "ProductCategory" ADD CONSTRAINT "ProductCategory_categoryId_fkey" FOREIGN KEY ("categoryId") REFERENCES "Category"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "Content" ADD CONSTRAINT "Content_clusterId_fkey" FOREIGN KEY ("clusterId") REFERENCES "ContentCluster"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "Content" ADD CONSTRAINT "Content_authorId_fkey" FOREIGN KEY ("authorId") REFERENCES "Author"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "Content" ADD CONSTRAINT "Content_reviewerId_fkey" FOREIGN KEY ("reviewerId") REFERENCES "Author"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "ContentProduct" ADD CONSTRAINT "ContentProduct_contentId_fkey" FOREIGN KEY ("contentId") REFERENCES "Content"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "ContentProduct" ADD CONSTRAINT "ContentProduct_productId_fkey" FOREIGN KEY ("productId") REFERENCES "Product"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "ContentCategory" ADD CONSTRAINT "ContentCategory_contentId_fkey" FOREIGN KEY ("contentId") REFERENCES "Content"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "ContentCategory" ADD CONSTRAINT "ContentCategory_categoryId_fkey" FOREIGN KEY ("categoryId") REFERENCES "Category"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "RelatedContent" ADD CONSTRAINT "RelatedContent_fromId_fkey" FOREIGN KEY ("fromId") REFERENCES "Content"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "RelatedContent" ADD CONSTRAINT "RelatedContent_toId_fkey" FOREIGN KEY ("toId") REFERENCES "Content"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "FAQItem" ADD CONSTRAINT "FAQItem_contentId_fkey" FOREIGN KEY ("contentId") REFERENCES "Content"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "SourceReference" ADD CONSTRAINT "SourceReference_contentId_fkey" FOREIGN KEY ("contentId") REFERENCES "Content"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "AffiliateClick" ADD CONSTRAINT "AffiliateClick_productId_fkey" FOREIGN KEY ("productId") REFERENCES "Product"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "AffiliateClick" ADD CONSTRAINT "AffiliateClick_contentId_fkey" FOREIGN KEY ("contentId") REFERENCES "Content"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "NavigationItem" ADD CONSTRAINT "NavigationItem_parentId_fkey" FOREIGN KEY ("parentId") REFERENCES "NavigationItem"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "AuditLog" ADD CONSTRAINT "AuditLog_adminId_fkey" FOREIGN KEY ("adminId") REFERENCES "AdminUser"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "ContentCluster" ADD CONSTRAINT "ContentCluster_pillarId_fkey" FOREIGN KEY ("pillarId") REFERENCES "Content"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "ClusterProduct" ADD CONSTRAINT "ClusterProduct_clusterId_fkey" FOREIGN KEY ("clusterId") REFERENCES "ContentCluster"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "ClusterProduct" ADD CONSTRAINT "ClusterProduct_productId_fkey" FOREIGN KEY ("productId") REFERENCES "Product"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "ClusterCategory" ADD CONSTRAINT "ClusterCategory_clusterId_fkey" FOREIGN KEY ("clusterId") REFERENCES "ContentCluster"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "ClusterCategory" ADD CONSTRAINT "ClusterCategory_categoryId_fkey" FOREIGN KEY ("categoryId") REFERENCES "Category"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "ProductSpec" ADD CONSTRAINT "ProductSpec_productId_fkey" FOREIGN KEY ("productId") REFERENCES "Product"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "ProductSpec" ADD CONSTRAINT "ProductSpec_sourceId_fkey" FOREIGN KEY ("sourceId") REFERENCES "EvidenceSource"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "ProductUseCaseScore" ADD CONSTRAINT "ProductUseCaseScore_productId_fkey" FOREIGN KEY ("productId") REFERENCES "Product"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "ProductUseCaseScore" ADD CONSTRAINT "ProductUseCaseScore_useCaseId_fkey" FOREIGN KEY ("useCaseId") REFERENCES "UseCase"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "ProductEvidenceRelation" ADD CONSTRAINT "ProductEvidenceRelation_fromId_fkey" FOREIGN KEY ("fromId") REFERENCES "Product"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "ProductEvidenceRelation" ADD CONSTRAINT "ProductEvidenceRelation_toId_fkey" FOREIGN KEY ("toId") REFERENCES "Product"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "PageManifest" ADD CONSTRAINT "PageManifest_contentId_fkey" FOREIGN KEY ("contentId") REFERENCES "Content"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "PageManifest" ADD CONSTRAINT "PageManifest_parentId_fkey" FOREIGN KEY ("parentId") REFERENCES "PageManifest"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "ContentAudit" ADD CONSTRAINT "ContentAudit_pageId_fkey" FOREIGN KEY ("pageId") REFERENCES "PageManifest"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "PageMetric" ADD CONSTRAINT "PageMetric_pageId_fkey" FOREIGN KEY ("pageId") REFERENCES "PageManifest"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "UseCaseMethod" ADD CONSTRAINT "UseCaseMethod_useCaseId_fkey" FOREIGN KEY ("useCaseId") REFERENCES "UseCase"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "UseCaseEvaluation" ADD CONSTRAINT "UseCaseEvaluation_productId_fkey" FOREIGN KEY ("productId") REFERENCES "Product"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "UseCaseEvaluation" ADD CONSTRAINT "UseCaseEvaluation_useCaseId_fkey" FOREIGN KEY ("useCaseId") REFERENCES "UseCase"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "UseCaseEvaluation" ADD CONSTRAINT "UseCaseEvaluation_methodId_fkey" FOREIGN KEY ("methodId") REFERENCES "UseCaseMethod"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

