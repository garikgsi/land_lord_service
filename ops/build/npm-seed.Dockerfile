FROM node:26.13.1-bookworm-slim
WORKDIR /build
COPY package.json package-lock.json ./
RUN --mount=type=bind,source=npm.tar.gz,target=/tmp/lls-packages.tar.gz,ro \
    --mount=type=cache,id=lls-npm-v1,target=/root/.npm,sharing=locked \
    tar -xzf /tmp/lls-packages.tar.gz -C /root/.npm && \
    npm ci --offline --no-fund --no-audit --ignore-scripts && \
    node -e "require.resolve('@rolldown/binding-linux-x64-gnu');require.resolve('lightningcss-linux-x64-gnu')" && \
    rm -rf node_modules
