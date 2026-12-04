FROM mcr.microsoft.com/playwright:v1.64.1-noble
WORKDIR /opt/medical-expense
RUN npm install --no-save --package-lock=false --ignore-scripts --no-audit --no-fund playwright@1.64.1
ENTRYPOINT ["node"]
