# Contributing to TalkTherapy

Thank you for your interest in contributing to TalkTherapy! This guide will help you understand our development process and how to make meaningful contributions to our mental health platform.

## 🌟 Project Overview

TalkTherapy is a Laravel and Vue.js-based platform that connects individuals with verified mental health professionals through:

- **Individual Therapy Sessions**: One-on-one therapy with licensed counsellors
- **Group Therapy Sessions**: Collaborative therapy sessions with multiple participants
- **Real-time Communications**: Chat functionality for therapy sessions and discussions
- **Counsellor Verification**: Robust verification system for mental health professionals
- **Session Management**: Scheduling, conducting, and tracking therapy sessions
- **Discussion Forums**: Counsellor-to-counsellor discussions for collaboration

## 🚀 Getting Started

### Prerequisites

- PHP 8.4+ (`composer.json` requires `^8.4`; the Docker images and CI use 8.4)
- Node.js 22 LTS
- MySQL 8.0+
- Docker & Docker Compose (recommended)

### Development Setup

1. **Clone the repository**
   ```bash
   git clone https://github.com/mr-robertamoah/TalkTherapy.git
   cd TalkTherapy
   ```

2. **Environment Configuration**
   ```bash
   # Copy and configure environment file
   cp .env.docker.example .env.docker
   ```
   
   **⚠️ Important**: Edit `.env.docker` to configure the following required settings:
   
   - **APP_KEY**: Generate using Docker container (see step 3 below)
   - **MAILGUN_DOMAIN**: Your Mailgun domain (required for email notifications)
   - **MAILGUN_SECRET**: Your Mailgun API key (required for email functionality)
   - **MAIL_USERNAME**: Your Mailgun SMTP username
   - **MAIL_PASSWORD**: Your Mailgun SMTP password
   - **SUPER_PASSWORD**: Choose a secure super admin password
   - **VITE_GOOGLE_API_KEY**: Google API key for location services (optional)

3. **Generate Application Key**
   ```bash
   # Copy the example file first
   cp .env.docker.example .env.docker
   
   # Start the PHP container to generate the key
   docker compose up -d php
   
   # Generate a new application key
   NEW_KEY=$(docker exec talktherapy-php php artisan key:generate --show)
   
   # Update the .env.docker file with the generated key
   sed -i "s|APP_KEY=base64:YOUR_APP_KEY_HERE|APP_KEY=$NEW_KEY|g" .env.docker
   
   # Verify the key was set correctly
   grep "APP_KEY=" .env.docker
   ```
   
   Then configure the remaining required settings in `.env.docker`:
   ```env
   MAILGUN_DOMAIN=mg.yourdomain.com
   MAILGUN_SECRET=your-mailgun-api-key
   MAIL_USERNAME=postmaster@mg.yourdomain.com
   MAIL_PASSWORD=your-mailgun-smtp-password
   SUPER_PASSWORD=your-secure-admin-password
   ```

   Organisations are off unless `ORGANIZATIONS_ENABLED` is set (SCRUM-600; servers leave it off until they should offer
   them). For local development turn them on in `.env.docker`:
   ```env
   ORGANIZATIONS_ENABLED=true
   ```

4. **Complete Docker Setup**
   ```bash
   # Start all containers
   docker compose up -d

   # Install dependencies
   docker exec talktherapy-php composer install
   docker exec talktherapy-vite npm install

   # Run migrations and seed data
   docker exec talktherapy-php php artisan migrate --seed
   ```

5. **Access the application**
   - Frontend: http://localhost:8000
   - Vite Dev Server: http://localhost:5173
   - WebSocket (Reverb): http://localhost:8080

### Alternative Setup (Manual)

If you prefer not to use Docker:

1. **Configure environment**
   ```bash
   cp .env.docker.example .env
   # Edit .env with your local database and mail settings
   ```

2. **Install dependencies**
   ```bash
   composer install
   npm install
   ```

3. **Database setup**
   ```bash
   php artisan migrate --seed
   ```

4. **Start services**
   ```bash
   # Terminal 1: Laravel development server
   php artisan serve

   # Terminal 2: Vite development server
   npm run dev

   # Terminal 3: Queue worker
   php artisan queue:work

   # Terminal 4: WebSocket server
   php artisan reverb:start
   ```

## 🏗️ Architecture Overview

### Backend (Laravel)
- **Models**: Core entities (User, Counsellor, Therapy, Session, Discussion, GroupTherapy)
- **Services**: Business logic layer (TherapyService, CounsellorService, etc.)
- **Actions**: Single-responsibility validation and business operations
- **DTOs**: Data Transfer Objects for clean data handling
- **Real-time**: Laravel Reverb for WebSocket connections

### Frontend (Vue.js 3)
- **Pages**: Main application routes
- **Components**: Reusable UI components
- **Composables**: Shared reactive logic
- **Echo**: Real-time client-side WebSocket handling

### Key Architecture Patterns
- **Service-Action Pattern**: Services orchestrate Actions for business logic
- **DTO Pattern**: Clean data transfer between layers
- **Repository Pattern**: Data access abstraction
- **Event Broadcasting**: Real-time notifications and updates

## 📋 Development Guidelines

### Code Style
- **PHP**: Follow PSR-12 standards
- **JavaScript/Vue**: Use ESLint configuration provided
- **Database**: Use descriptive migration names and follow Laravel conventions

### Git Workflow & Branch Strategy

We follow a **three-branch workflow** for organized development and deployment:

#### **Branch Structure**
- **`main`**: Production-ready code (protected - maintainer only)
- **`testing`**: Pre-production testing environment (protected - maintainer only)  
- **`develop`**: Main development branch (all contributions merge here)

#### **Contribution Workflow**

**Option 1: Fork & Pull Request (Recommended for external contributors)**
1. Fork the repository on GitHub
2. Clone your fork: `git clone https://github.com/YOUR_USERNAME/TalkTherapy.git`
3. Add upstream remote: `git remote add upstream https://github.com/mr-robertamoah/TalkTherapy.git`
4. Create feature branch from develop: `git checkout -b feature/your-feature-name develop`
5. Make your changes and commit with conventional commits
6. Push to your fork: `git push origin feature/your-feature-name`
7. Create Pull Request targeting the **`develop`** branch

**Option 2: Direct Clone (For collaborators with write access)**
1. Clone the repository: `git clone https://github.com/mr-robertamoah/TalkTherapy.git`
2. Switch to develop: `git checkout develop`
3. Create feature branch: `git checkout -b feature/your-feature-name`
4. Make your changes and commit
5. Push feature branch: `git push origin feature/your-feature-name`
6. Create Pull Request targeting the **`develop`** branch

#### **Commit Convention**
Use conventional commits for clear history:
- `feat:` - New features
- `fix:` - Bug fixes
- `docs:` - Documentation changes
- `style:` - Code formatting (no logic changes)
- `refactor:` - Code refactoring
- `test:` - Adding or updating tests
- `chore:` - Maintenance tasks

#### **Branch Progression**
```
feature/issue → develop → testing → main
     ↑              ↑         ↑        ↑
   Your work    Integration  QA    Production
```

#### **Important Rules**
- ⚠️ **Never push directly to `main` or `testing`** - These are protected branches
- ✅ **Always target `develop`** in your pull requests
- 🔄 **Keep your branch updated**: Regularly sync with `develop`
- 🧪 **Test thoroughly** before submitting PRs

### Testing
- Write unit tests for Services and Actions
- Use Feature tests for API endpoints
- Test real-time functionality thoroughly
- Run tests before submitting PRs: `php artisan test`

## 🎯 Contribution Areas

### High-Priority Areas
1. **Group Therapy Enhancement**: Complete group therapy functionality
2. **Mobile Responsiveness**: Improve mobile user experience
3. **Performance Optimization**: Database queries and frontend optimization
4. **Accessibility**: WCAG compliance improvements
5. **Test Coverage**: Expand test suite

### Feature Contributions
- **New Therapy Types**: Additional therapy session formats
- **Payment Integration**: Secure payment processing
- **Advanced Scheduling**: Calendar integration and availability management
- **Analytics Dashboard**: Usage statistics and insights
- **Multi-language Support**: Internationalization

### Documentation
- API documentation improvements
- User guides and tutorials
- Developer documentation
- Code comments and inline documentation

## 🐛 Bug Reports

When reporting bugs, please include:
- **Environment**: Browser, OS, device type
- **Steps to reproduce**: Detailed reproduction steps
- **Expected vs actual behavior**
- **Screenshots/videos** if applicable
- **Console errors** or relevant logs

## 🔧 Development Tips

### Database Structure
- **Users**: Platform users who can become counsellors
- **Counsellors**: Verified mental health professionals
- **Therapies**: Individual therapy relationships
- **GroupTherapies**: Group therapy sessions
- **Sessions**: Individual therapy/discussion sessions
- **Discussions**: Counsellor collaboration spaces
- **Messages**: Real-time chat messages

### Real-time Features
- All chat functionality uses Laravel Reverb
- WebSocket channels for therapies, discussions, and sessions
- Echo client handles real-time updates on frontend

### Key Services
- **TherapyService**: Individual therapy management
- **CounsellorService**: Counsellor verification and management
- **SessionService**: Session scheduling and management
- **MessageService**: Chat and communication handling

## 🚦 Pull Request Process

1. **Fork/Clone and Branch**: Create a feature branch from `develop`
2. **Develop**: Implement your changes following our guidelines
3. **Test**: Ensure all tests pass and add new tests if needed
4. **Document**: Update documentation if needed
5. **Submit**: Create a pull request targeting **`develop`** branch

### PR Requirements
- [ ] **Targets `develop` branch** (not main or testing)
- [ ] All tests pass
- [ ] Code follows style guidelines
- [ ] Documentation updated (if applicable)
- [ ] No console errors or warnings
- [ ] Feature works in both individual and group contexts
- [ ] Real-time functionality tested

## 🏷️ Issue Labels

- `bug`: Something isn't working correctly
- `enhancement`: New feature or improvement
- `documentation`: Documentation improvements
- `good first issue`: Good for newcomers
- `help wanted`: Community help needed
- `priority-high`: Critical issues
- `real-time`: WebSocket/real-time related
- `therapy`: Individual therapy features
- `group-therapy`: Group therapy features
- `counsellor`: Counsellor-specific features

## 🤝 Community Guidelines

- **Be respectful**: Maintain professional and inclusive communication
- **Be patient**: Mental health technology requires careful consideration
- **Be thorough**: Test thoroughly, especially real-time features
- **Ask questions**: Don't hesitate to ask for clarification
- **Share knowledge**: Help other contributors learn

## 📚 Resources

### Documentation
- [Laravel Documentation](https://laravel.com/docs)
- [Vue.js Documentation](https://vuejs.org/)
- [Laravel Reverb Documentation](https://laravel.com/docs/reverb)
- [Inertia.js Documentation](https://inertiajs.com/)

### Mental Health Considerations
- Follow HIPAA-like privacy guidelines
- Ensure secure data handling
- Consider accessibility for users with different abilities
- Maintain professional standards for therapy platform

## 🆘 Getting Help

- **GitHub Issues**: For bug reports and feature requests
- **Discussions**: For questions and general discussion
- **Email**: mr_robertamoah@yahoo.com for sensitive matters

## 📝 License

By contributing to TalkTherapy, you agree that your contributions will be licensed under the same license as the project.

---

Thank you for helping us build a platform that makes mental health support more accessible! 🧠💚
