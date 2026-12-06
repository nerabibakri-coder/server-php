FROM node:20-bookworm-slim

# تثبيت PHP مع مكتبات cURL و XML و mbstring المطلوبة لسكربتات الـ RSS
RUN apt-get update && apt-get install -y --no-install-recommends \
    php-cli \
    php-curl \
    php-xml \
    php-mbstring \
    ca-certificates \
    && rm -rf /var/lib/apt/lists/*

# تفعيل أداة pnpm
RUN corepack enable && corepack prepare pnpm@latest --activate

WORKDIR /app

# نسخ كل ملفات المشروع
COPY . .

# تثبيت الحزم وبناء السيرفر
RUN pnpm install --no-frozen-lockfile
RUN pnpm --filter @workspace/api-server run build

# ضبط منفذ Koyeb الافتراضي
ENV PORT=8000
ENV NODE_ENV=production

EXPOSE 8000

# تشغيل السيرفر من مجلد api-server حتى يجد مجلد php بجانبه
WORKDIR /app/artifacts/api-server
CMD ["pnpm", "run", "start"]
