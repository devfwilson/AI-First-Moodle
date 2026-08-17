# Receptor del webhook de resultados (Cambio 3).
# Tag exacto, no :latest — misma política que el resto del stack.
FROM node:22.14-alpine

ENV NODE_ENV=production
WORKDIR /app

# Capa de dependencias separada: cambiar index.js no reinstala express.
COPY package.json ./
RUN npm install --omit=dev --no-audit --no-fund

COPY index.js ./

# La imagen node trae el usuario 'node' sin privilegios. Un receptor expuesto
# a la red no tiene por qué correr como root.
USER node

EXPOSE 3000

CMD ["node", "index.js"]
