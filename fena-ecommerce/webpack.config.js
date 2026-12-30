/* EU Banks Update 1.5.7 — TortoiseSVN touch (no webhook RSA in this package). */
const path = require('path');
const DependencyExtractionWebpackPlugin = require('@woocommerce/dependency-extraction-webpack-plugin');

module.exports = {
  entry: './assets/js/block.js',
  output: {
    path: path.resolve(__dirname, 'assets/js'),
    filename: 'block.build.js',
  },
  module: {
    rules: [
      {
        test: /\.js$/,
        exclude: /node_modules/,
        use: {
          loader: 'babel-loader',
          options: {
            presets: [
              '@babel/preset-env',
              '@babel/preset-react' // ✅ Add this
            ],
          },
        },
      },
    ],
  },
  plugins: [new DependencyExtractionWebpackPlugin()],
  mode: 'development',
};
