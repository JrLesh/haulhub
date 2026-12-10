FROM node:24-bookworm-slim AS frontend
WORKDIR /build
COPY frontend/package.json frontend/package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY frontend/index.html frontend/tsconfig.json frontend/vite.config.ts ./
COPY frontend/src ./src
COPY frontend/public ./public
RUN npm run build
FROM nginx:stable-alpine
COPY deploy/staging/nginx.conf /etc/nginx/conf.d/default.conf
COPY deploy/staging/fastcgi-haulhub.conf /etc/nginx/fastcgi-haulhub.conf
COPY --from=frontend /build/dist/ /usr/share/nginx/html/
EXPOSE 8080
