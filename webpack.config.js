const path = require("path");
const MiniCssExtractPlugin = require("mini-css-extract-plugin");
const Dotenv = require("dotenv-webpack");
const CopyPlugin = require("copy-webpack-plugin");
const fs = require("fs");

// Production builds read .env (gitignored, optional local override) and fall
// back to the committed .env.example, so a clean checkout (CI, release) still
// embeds the public API URLs.
const prodEnvFile = fs.existsSync(path.resolve(__dirname, ".env"))
  ? path.resolve(__dirname, ".env")
  : path.resolve(__dirname, ".env.example");

module.exports = (env, argv) => {
  const isProd = argv.mode === "production";

  return {
    entry: "./src/index.js",
    output: {
      path: path.resolve(__dirname, "build"),
      filename: "index.js",
      publicPath: "",
    },
    module: {
      rules: [
        {
          test: /\.[jt]sx?$/,
          exclude: /node_modules/,
          use: "babel-loader",
        },
        {
          test: /\.css$/,
          use: [
            isProd ? MiniCssExtractPlugin.loader : "style-loader",
            "css-loader",
            "postcss-loader",
          ],
        },
        {
          test: /\.scss$/,
          use: [
            isProd ? MiniCssExtractPlugin.loader : "style-loader",
            "css-loader",
            "postcss-loader",
            "sass-loader",
          ],
        },
      ],
    },
    resolve: {
      extensions: [".js", ".jsx", ".ts", ".tsx"],
    },
    plugins: [
      new MiniCssExtractPlugin({
        filename: "index.css",
      }),
      new Dotenv({
        path: isProd
          ? prodEnvFile // Production builds load .env, else .env.example
          : path.resolve(__dirname, ".env.local"), // Development loads .env.local
        safe: false,
        allowEmptyValues: true,
        systemvars: false,
        silent: false,
      }),
      // Copy all PHP files to the build folder, excluding unnecessary files.
      new CopyPlugin({
        patterns: [
          {
            from: "**/*.php",
            context: __dirname,
            globOptions: {
              ignore: [
                "**/node_modules/**",
                "**/vendor/**",
                "**/build/**",
                "**/.DS_Store",
                "**/.env",
                "**/.env.local",
                "**/.gitignore",
                "**/*.map",
                "**/src/**",
              ],
            },
          },
        ],
      }),
    ],
    devServer: {
      static: {
        directory: path.join(__dirname, "build"),
      },
      compress: true,
      port: 3002, // your chosen port
      hot: false, // disable hot module replacement
      open: false,
      watchFiles: ["src/**/*"],
      devMiddleware: {
        writeToDisk: true, // write assets to disk in dev mode
      },
      allowedHosts: "all", // Allow any host
    },
    devtool: isProd ? "source-map" : "eval-source-map",
  };
};
