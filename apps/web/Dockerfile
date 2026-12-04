# syntax=docker/dockerfile:1
#
# Sendscape dashboard (React + Vite): build the static SPA, then serve it with
# nginx, which also proxies /api to the API container.

# --- build ---
FROM node:22-alpine AS build
WORKDIR /app

COPY package.json package-lock.json ./
RUN npm ci

COPY . .

# Baked into the quickstart snippets and docs the dashboard shows. Set them to
# your instance's public addresses (docker-compose passes them from .env).
ARG VITE_PUBLIC_API_URL=http://localhost:8000
ARG VITE_SITE_URL=http://localhost:8080
ARG VITE_SMTP_HOST=localhost
ENV VITE_PUBLIC_API_URL=$VITE_PUBLIC_API_URL
ENV VITE_SITE_URL=$VITE_SITE_URL
ENV VITE_SMTP_HOST=$VITE_SMTP_HOST

RUN npm run build

# --- serve ---
FROM nginx:alpine

# The nginx image runs envsubst on *.template at boot, filling ${BACKEND_URL}.
COPY nginx.conf /etc/nginx/templates/default.conf.template
COPY --from=build /app/dist /usr/share/nginx/html

EXPOSE 80
